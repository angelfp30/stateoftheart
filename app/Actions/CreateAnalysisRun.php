<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\PdfStructureStatus;
use App\Models\AnalysisRun;
use App\Models\Document;
use App\Models\Project;
use App\Models\RunDocument;
use App\Models\User;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\ProjectFileLock;
use App\Support\BibliographicMetadata;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CreateAnalysisRun
{
    public function __construct(private DocumentFiles $files, private ProjectFileLock $locks) {}

    /** @param list<int> $documentIds
     * @param  array<string, mixed>|null  $configuration
     */
    public function handle(User $user, Project $project, array $documentIds, string $idempotencyKey, ?array $configuration = null): AnalysisRun
    {
        Gate::forUser($user)->authorize('create', [AnalysisRun::class, $project]);
        Validator::make(['documents' => $documentIds, 'key' => $idempotencyKey], [
            'documents' => ['required', 'array', 'list', 'min:5'],
            'documents.*' => ['required', 'integer', 'min:1', 'distinct'],
            'key' => ['required', 'uuid'],
        ])->validate();
        $documentIds = array_map(intval(...), $documentIds);
        $idempotencyKey = strtolower($idempotencyKey);
        $configuration = AnalysisConfiguration::validate($configuration ?? AnalysisConfiguration::defaults());

        return $this->locks->exclusive($project->id, function () use ($user, $project, $documentIds, $idempotencyKey, $configuration): AnalysisRun {
            $current = Project::query()->findOrFail($project->id);
            Gate::forUser($user)->authorize('create', [AnalysisRun::class, $current]);
            // File IO happens under the existing physical lock, outside a DB transaction.
            $documents = $current->documents()->whereIn('id', $documentIds)->get()->keyBy('id');
            if ($documents->count() !== count($documentIds)) {
                throw ValidationException::withMessages(['documents' => 'La selección contiene documentos inexistentes o ajenos al proyecto.']);
            }
            foreach ($documents as $document) {
                $this->assertEligible($document);
                fclose($this->files->verifiedStream($document));
            }

            return DB::transaction(function () use ($user, $current, $documents, $documentIds, $idempotencyKey, $configuration): AnalysisRun {
                $locked = Project::query()->whereKey($current->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($user)->authorize('create', [AnalysisRun::class, $locked]);
                $topic = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $locked->research_topic ?? '') ?? '';
                Validator::make(['topic' => $topic], ['topic' => ['required', 'string', 'max:10000']])->validate();
                $selected = $locked->documents()->whereIn('id', $documentIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                if ($selected->count() !== count($documentIds)) {
                    throw ValidationException::withMessages(['documents' => 'La selección cambió durante la creación.']);
                }
                $snapshots = [];
                foreach ($documentIds as $offset => $id) {
                    $document = $selected->get($id);
                    if ($document === null) {
                        throw ValidationException::withMessages(['documents' => 'La selección cambió durante la creación.']);
                    }
                    $this->assertEligible($document);
                    if ($document->only(['sha256', 'size', 'mime', 'storage_disk', 'private_path']) !== $documents->get($id)?->only(['sha256', 'size', 'mime', 'storage_disk', 'private_path'])) {
                        throw ValidationException::withMessages(['documents' => 'La identidad del archivo cambió durante la verificación.']);
                    }
                    $snapshots[] = [
                        'project_id' => $locked->id,
                        'document_id' => $id,
                        'sha256_snapshot' => $document->sha256,
                        'original_name_snapshot' => $document->original_name,
                        'size_snapshot' => $document->size,
                        'mime_snapshot' => $document->mime,
                        'position' => $offset + 1,
                    ];
                }
                $fingerprint = hash('sha256', json_encode([
                    'fingerprint_version' => 1, 'project_id' => $locked->id,
                    'topic' => $topic, 'configuration' => $configuration, 'documents' => $snapshots,
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $existing = $locked->analysisRuns()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing !== null) {
                    if (! hash_equals($existing->input_fingerprint, $fingerprint)) {
                        throw ValidationException::withMessages(['idempotency_key' => 'La clave ya corresponde a otros insumos de análisis.']);
                    }

                    return $existing;
                }
                $run = new AnalysisRun;
                $run->forceFill([
                    'project_id' => $locked->id, 'idempotency_key' => $idempotencyKey,
                    'input_fingerprint' => $fingerprint, 'topic_snapshot' => $topic,
                    'configuration_snapshot' => $configuration,
                ])->save();
                foreach ($snapshots as $snapshot) {
                    (new RunDocument)->forceFill(['run_id' => $run->id, ...$snapshot,
                        'bibliographic_metadata_snapshot' => BibliographicMetadata::validate($selected->get($snapshot['document_id'])->bibliographic_metadata),
                    ])->save();
                }

                return $run;
            });
        });
    }

    private function assertEligible(Document $document): void
    {
        if ($document->status !== DocumentStatus::Stored || $document->pdf_structure_status !== PdfStructureStatus::ValidByLocalParser || $document->mime !== 'application/pdf') {
            throw ValidationException::withMessages(['documents' => 'Todos los PDF seleccionados deben estar almacenados y admitidos estructuralmente.']);
        }
    }
}
