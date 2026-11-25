<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Enums\PdfStructureStatus;
use App\Models\AnalysisRun;
use App\Models\FileSearchProviderControl;
use App\Models\Project;
use App\Models\RunFileSearch;
use App\Models\RunFileSearchDocument;
use App\Models\User;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\ProjectFileLock;
use App\Services\FileSearch\FileSearchTrial;
use App\Services\FileSearch\LocalPreparationWork;
use App\Services\FileSearch\OperationalPolicy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

class RequestFileSearchPreparation
{
    public function __construct(private DocumentFiles $files, private ProjectFileLock $locks) {}

    public function handle(#[\SensitiveParameter] User $user, #[\SensitiveParameter] AnalysisRun $run): RunFileSearch
    {
        // Never hash entire originals while a caller holds a database transaction.
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Preparation requests require an independent transaction.');
        }
        $run = AnalysisRun::query()->findOrFail($run->id);
        Gate::forUser($user)->authorize('create', [RunFileSearch::class, $run]);
        LocalPreparationWork::configuration($run);
        FileSearchTrial::entry($run->id);
        $key = config('file_search.provider_project_key');
        $policy = OperationalPolicy::configured($key, config('file_search.operational_policy'));

        return $this->locks->exclusive($run->project_id, function () use ($user, $run, $key, $policy): RunFileSearch {
            $run = $run->fresh();
            Gate::forUser($user)->authorize('create', [RunFileSearch::class, $run]);
            $selection = $run->runDocuments()->get();
            $snapshots = [];
            $identities = [];
            foreach ($selection as $offset => $selected) {
                $document = $selected->document;
                if ($document === null || $selected->project_id !== $run->project_id
                    || $document->project_id !== $run->project_id || $selected->position !== $offset + 1
                    || $document->status !== DocumentStatus::Stored || $document->pdf_structure_status !== PdfStructureStatus::ValidByLocalParser
                    || $document->mime !== 'application/pdf' || $selected->sha256_snapshot !== $document->sha256
                    || $selected->size_snapshot !== $document->size || $selected->mime_snapshot !== $document->mime
                    || $selected->original_name_snapshot !== $document->original_name) {
                    $this->invalidSelection();
                }
                fclose($this->files->verifiedStream($document));
                $identities[$document->id] = $document->getRawOriginal();
                $snapshots[] = $selected->only(['project_id', 'document_id', 'sha256_snapshot', 'original_name_snapshot', 'size_snapshot', 'mime_snapshot', 'position']);
            }
            $configuration = AnalysisConfiguration::validate($run->configuration_snapshot);
            $fingerprint = hash('sha256', json_encode([
                'fingerprint_version' => 1, 'project_id' => $run->project_id, 'topic' => $run->topic_snapshot,
                'configuration' => $configuration, 'documents' => $snapshots,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            if (count($snapshots) < 5 || ! hash_equals($run->input_fingerprint, $fingerprint)
                || $selection->sum('size_snapshot') > $policy['max_input_bytes']) {
                $this->invalidSelection();
            }

            return DB::transaction(function () use ($user, $run, $key, $policy, $selection, $identities): RunFileSearch {
                Project::query()->whereKey($run->project_id)->lockForUpdate()->firstOrFail();
                // F1/F2.2 order: physical lock, project, originals by ID, then run and preparation.
                $documents = $run->project->documents()->whereIn('id', array_keys($identities))->orderBy('id')->lockForUpdate()->get();
                if ($documents->count() !== count($identities)) {
                    $this->invalidSelection();
                }
                foreach ($documents as $document) {
                    if ($document->getRawOriginal() !== $identities[$document->id]) {
                        $this->invalidSelection();
                    }
                }
                $current = AnalysisRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($user)->authorize('create', [RunFileSearch::class, $current]);
                LocalPreparationWork::configuration($current);
                if ($current->getRawOriginal() !== $run->getRawOriginal()
                    || $current->runDocuments()->get()->map->getRawOriginal()->all() !== $selection->map->getRawOriginal()->all()) {
                    $this->invalidSelection();
                }
                $preparation = RunFileSearch::query()->whereKey($current->id)->lockForUpdate()->first();
                if ($preparation?->getAttribute('requested_at') !== null) {
                    // Repeats never reset the durable scheduling clock or request identity.
                    return $preparation;
                }
                if ($preparation !== null && ! LocalPreparationWork::pristine($preparation)) {
                    throw new LogicException('Existing preparation is not eligible for a local request.');
                }
                // Register an idle scope only. No permit, lease, quota or remote intent is acquired.
                $control = FileSearchProviderControl::query()->where('provider_project_key', $key)->first();
                if ($control === null) {
                    try {
                        $control = DB::transaction(function () use ($key, $policy): FileSearchProviderControl {
                            $control = new FileSearchProviderControl;
                            $control->forceFill(['provider_project_key' => $key, 'policy_snapshot' => $policy])->save();

                            return $control;
                        });
                    } catch (UniqueConstraintViolationException) {
                        // Another project may have registered the same idle scope concurrently.
                        $control = FileSearchProviderControl::query()->where('provider_project_key', $key)->firstOrFail();
                    }
                }
                if (OperationalPolicy::validate($control->policy_snapshot) !== $policy) {
                    throw new LogicException('File Search provider policy differs from configuration.');
                }
                $preparation ??= (new RunFileSearch)->forceFill(['run_id' => $current->id, 'correlation_key' => (string) Str::uuid()]);
                $requested = now();
                if (! $preparation->exists) {
                    $preparation->setCreatedAt($requested);
                }
                $preparation->forceFill([
                    'provider_project_key' => $key, 'requested_by_user_id' => $user->id,
                    'requested_at' => $requested, 'execution_policy_snapshot' => $policy,
                    'next_action_at' => $requested->copy()->addSeconds(LocalPreparationWork::RECOVERY_DELAY_SECONDS),
                ])->save();
                foreach ($selection as $selected) {
                    if (! $preparation->documents()->whereKey($selected->id)->exists()) {
                        (new RunFileSearchDocument)->forceFill([
                            'run_id' => $current->id, 'run_document_id' => $selected->id, 'correlation_key' => (string) Str::uuid(),
                        ])->save();
                    }
                }
                LocalPreparationWork::dispatch($current->id);

                return $preparation;
            });
        });
    }

    private function invalidSelection(): never
    {
        throw ValidationException::withMessages(['documents' => 'La selección inmutable o sus originales privados no pueden verificarse.']);
    }
}
