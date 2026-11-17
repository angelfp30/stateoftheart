<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\PdfStructureStatus;
use App\Enums\TextDiagnostic;
use App\Exceptions\UnconfirmedDocumentUpload;
use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\PdfProbe;
use App\Services\Documents\ProjectFileLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class UploadDocument
{
    public function __construct(private PdfProbe $probe, private DocumentFiles $files) {}

    public function handle(User $user, Project $project, UploadedFile $file): Document
    {
        Gate::forUser($user)->authorize('create', [Document::class, $project]);
        if (! $file->isValid() || $file->getSize() < 1
            || $file->getSize() > (int) config('documents.max_file_size_kb') * 1024
            || $file->getMimeType() !== 'application/pdf') {
            $this->reject('Selecciona un PDF válido dentro del tamaño permitido.');
        }
        $result = $this->probe->inspect($file->getPathname());
        if (($result['structure'] ?? null) === 'invalid') {
            $this->reject('El archivo presenta daños o una estructura PDF inválida.');
        }
        if (($result['structure'] ?? null) !== 'valid_by_local_parser') {
            $message = match ($result['reason'] ?? null) {
                'local_memory_limit' => 'El inspector local agotó su límite de memoria. No se pudo verificar la estructura de este PDF.',
                'local_timeout' => 'La inspección agotó el tiempo disponible. No se pudo confirmar la estructura del PDF; puedes reintentar.',
                'local_worker_failed', 'local_configuration_error', 'parser_unavailable', 'unreadable_file' => 'Ocurrió un fallo técnico durante la inspección. No se pudo verificar el PDF; puedes reintentar.',
                'encryption_not_supported' => 'El inspector local no pudo verificar este PDF cifrado. Prueba una copia sin protección si tienes autorización.',
                'local_parser_warning' => 'La estructura del PDF es inconclusa: el parser local emitió advertencias.',
                default => 'El inspector local no pudo confirmar la estructura del PDF. El resultado es inconcluso.',
            };
            $this->reject($message.' No se ha almacenado. Esto no certifica corrupción ni incompatibilidad con Gemini.');
        }
        $hash = hash_file('sha256', $file->getPathname());
        if ($hash === false || ! hash_equals($hash, (string) ($result['sha256'] ?? ''))
            || (int) ($result['bytes'] ?? 0) !== $file->getSize()
            || TextDiagnostic::tryFrom((string) ($result['text_diagnostic'] ?? '')) === null) {
            $this->reject('No se pudo comprobar la integridad del archivo recibido.');
        }
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $name = mb_substr(trim(preg_replace('/\p{C}/u', '', $name) ?? ''), 0, 255);
        $metadata = [
            'sha256' => $hash, 'size' => $file->getSize(), 'mime' => 'application/pdf',
            'original_name' => $name !== '' ? $name : 'document.pdf',
            'pdf_structure_status' => PdfStructureStatus::ValidByLocalParser,
            'text_diagnostic' => (string) $result['text_diagnostic'],
            'diagnostic_code' => isset($result['reason']) ? mb_substr((string) $result['reason'], 0, 64) : null,
            'local_parser_version' => isset($result['parser_version']) ? mb_substr((string) $result['parser_version'], 0, 32) : null,
            'local_inspected_at' => now(),
        ];
        try {
            $document = $this->reserve($user, $project, $metadata);
        } catch (AuthorizationException|ModelNotFoundException|ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            $this->reject('No se pudo reservar la carga. Inténtalo de nuevo.');
        }
        if ($document->status === DocumentStatus::Stored) {
            return $document;
        }
        try {
            $this->files->write($file, $document);

            return $this->publish($user, $document);
        } catch (Throwable) {
            $this->fail($document);
            throw UnconfirmedDocumentUpload::withMessages(['file' => 'No se pudo completar o confirmar el almacenamiento. Puedes volver a enviar el mismo PDF; se comprobará el intento anterior.']);
        }
    }

    /** @param array<string, mixed> $metadata */
    public function reserve(User $user, Project $project, array $metadata): Document
    {
        return app(ProjectFileLock::class)->exclusive($project->id, fn () => DB::transaction(function () use ($user, $project, $metadata): Document {
            $locked = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('create', [Document::class, $locked]);
            if (min((int) config('documents.max_files_per_project'), (int) config('documents.max_project_size_kb'),
                (int) config('documents.upload_reservation_ttl_seconds')) <= 0) {
                $this->reject('Los límites de carga no están configurados correctamente.');
            }
            // Bounded by active quota; never process complete document history.
            $expired = $locked->documents()->where('status', DocumentStatus::Uploading->value)
                ->where('upload_expires_at', '<=', now()->format('Y-m-d H:i:sP'))->lockForUpdate()->get();
            $recovered = null;
            foreach ($expired as $old) {
                $this->reconcile($old);
                if ($old->sha256 === $metadata['sha256'] && $old->status === DocumentStatus::Stored) {
                    $recovered = $old;
                }
            }
            if ($recovered !== null) {
                return $recovered;
            }
            $document = $locked->documents()->where('sha256', (string) $metadata['sha256'])->lockForUpdate()->first();
            if ($document !== null) {
                if ($document->status === DocumentStatus::Stored) {
                    $this->reject('Este PDF ya está cargado en el proyecto.');
                }
                if (in_array($document->status, [DocumentStatus::Deleting, DocumentStatus::DeletionFailed], true)) {
                    $this->reject('Este documento tiene una eliminación pendiente y no puede volver a cargarse.');
                }
                // A final file can exist after a commit failure, even before expiry.
                if ($this->files->finalExists($document)) {
                    $this->reconcile($document);
                    if ($document->status === DocumentStatus::Stored) {
                        return $document;
                    }
                }
                if ($document->status === DocumentStatus::Uploading) {
                    $this->reject('Ya hay una carga en curso para este PDF. Espera a que termine o venza su reserva.');
                }
                $this->reconcile($document);
                if ($document->error_code !== 'upload_failed_clean') {
                    $this->reject('El intento anterior conserva archivos pendientes. Reintenta cuando el almacenamiento esté disponible.');
                }
            }
            $usage = $this->usage($locked);
            if ((int) config('documents.max_files_per_project') < $usage['count'] + 1) {
                $this->reject('El proyecto alcanzó el límite de documentos, incluidas sus reservas pendientes.');
            }
            if ((int) config('documents.max_project_size_kb') * 1024 < $usage['bytes'] + (int) $metadata['size']) {
                $this->reject('La carga supera el espacio máximo del proyecto, incluidas sus reservas pendientes.');
            }
            $token = (string) Str::uuid();
            if ($document === null) {
                $document = new Document;
                $document->project_id = $locked->id;
            } else {
                $document->transitionTo(DocumentStatus::Uploading);
            }
            $document->forceFill($metadata);
            $document->storage_disk = 'documents';
            $document->private_path = 'projects/'.$locked->id.'/'.$token.'.pdf';
            $document->upload_token = $token;
            $document->upload_expires_at = Carbon::now()->addSeconds((int) config('documents.upload_reservation_ttl_seconds'));
            $document->error_code = null;
            $document->save();

            return $document;
        }));
    }

    /**
     * Must be called while holding the project lock.
     *
     * @return array{count: int, bytes: int}
     */
    public function usage(Project $project): array
    {
        $rows = $project->documents()->where(function ($query): void {
            $query->where('status', '!=', DocumentStatus::UploadFailed->value)
                ->orWhereNull('error_code')->orWhere('error_code', '!=', 'upload_failed_clean');
        })->get(['size']);

        return ['count' => $rows->count(), 'bytes' => (int) $rows->sum('size')];
    }

    public function publish(User $user, Document $reservation): Document
    {
        return app(ProjectFileLock::class)->exclusive($reservation->project_id, function () use ($user, $reservation): Document {
            $current = Document::query()->find($reservation->id);
            if ($current === null || $current->status !== DocumentStatus::Uploading
                || $current->upload_token !== $reservation->upload_token || $current->hasExpiredUploadReservation()) {
                $this->reject('La reserva de carga venció o fue renovada. Vuelve a enviar el archivo.');
            }
            if (! $this->files->matches($reservation, $this->files->temporary($reservation))) {
                $this->reject('La copia privada no coincide con el PDF recibido.');
            }

            return DB::transaction(function () use ($user, $reservation): Document {
                $project = Project::query()->whereKey($reservation->project_id)->lockForUpdate()->firstOrFail();
                Gate::forUser($user)->authorize('create', [Document::class, $project]);
                $document = $project->documents()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
                if ($document->status !== DocumentStatus::Uploading
                    || $document->upload_token !== $reservation->upload_token
                    || $document->upload_expires_at === null || $document->hasExpiredUploadReservation()) {
                    $this->reject('La reserva de carga venció o fue renovada. Vuelve a enviar el archivo.');
                }
                $this->files->publish($document);
                $document->transitionTo(DocumentStatus::Stored);
                $document->error_code = null;
                $document->save();

                return $document;
            });
        });
    }

    // No exception containing filesystem paths or document contents reaches logs.
    public function fail(Document $reservation): void
    {
        try {
            app(ProjectFileLock::class)->exclusive($reservation->project_id, fn () => DB::transaction(function () use ($reservation): void {
                Project::query()->whereKey($reservation->project_id)->lockForUpdate()->firstOrFail();
                $current = Document::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
                if ($current->status !== DocumentStatus::Uploading
                    || $current->upload_token !== $reservation->upload_token) {
                    if ($current->private_path !== $reservation->private_path) {
                        $this->files->cleanTemporary($reservation);
                    }

                    return;
                }
                // A published file may be valid even if commit acknowledgement was lost.
                if ($this->files->finalExists($current)) {
                    return;
                }
                $clean = $this->files->cleanTemporary($current);
                $current->transitionTo(DocumentStatus::UploadFailed);
                $current->error_code = $clean ? 'upload_failed_clean' : 'upload_cleanup_pending';
                $current->save();
            }));
        } catch (Throwable) {
            // Leave reservation and files intact when their actual state is uncertain.
        }
    }

    private function reconcile(Document $document): void
    {
        try {
            if ($this->files->finalExists($document)) {
                if ($document->pdf_structure_status === PdfStructureStatus::ValidByLocalParser
                    && $this->files->matches($document, $document->private_path)) {
                    if ($document->status === DocumentStatus::UploadFailed) {
                        $document->transitionTo(DocumentStatus::Uploading);
                        $document->upload_token = (string) Str::uuid();
                        $document->upload_expires_at = Carbon::now()->addSeconds((int) config('documents.upload_reservation_ttl_seconds'));
                        $document->save();
                    }
                    $document->transitionTo(DocumentStatus::Stored);
                    $document->error_code = null;
                    $document->save();
                }

                return;
            }
            $clean = $this->files->cleanTemporary($document);
            if ($document->status === DocumentStatus::Uploading) {
                $document->transitionTo(DocumentStatus::UploadFailed);
            }
            $document->error_code = $clean ? 'upload_failed_clean' : 'upload_cleanup_pending';
            $document->save();
        } catch (Throwable) {
            // Conservatively retain quota when storage cannot be inspected.
        }
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
