<?php

namespace App\Services\FileSearch;

use App\Models\AnalysisRun;
use App\Models\FileSearchOperation;
use App\Models\Project;
use App\Models\RunFileSearch;
use App\Models\RunScientificProcessing;
use App\Services\Operations\SystemdWorkerBoundary;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** The existing archive authority is extended only for failed, partially cleaned run 3. */
trait ClosesRunThreeIncident
{
    /** @return array<string,mixed> */
    private function receiptThree(RunFileSearch $p): array
    {
        $snapshot = json_decode($this->read('inspect.json', 3), true, 64, JSON_THROW_ON_ERROR);
        $current = RunThreeClosureEvidence::inspect($p);
        $this->need($current['canonical'] === $snapshot['canonical'] && $current['documents'] === $snapshot['documents']
            && $current['store'] === $snapshot['store'] && $current['provider_project_key'] === $snapshot['provider_project_key']
            && $current['manifest'] === $snapshot['manifest']);
        foreach (['root_ids', 'cleanup_root_count', 'cut_a_used', 'science_charge', 'historical_unresolved'] as $field) {
            $this->need($current[$field] === $snapshot[$field]);
        }
        $receipt = json_decode($this->read('closure.json', 3), true, 64, JSON_THROW_ON_ERROR);
        $this->need(hash('sha256', $this->read('cut-A.json', 3)) === $snapshot['canonical']['cut_a']);
        RunThreeClosureEvidence::validate($snapshot, $receipt, fn ($file) => $this->read($file, 3), app()->environment('testing'));

        return $receipt;
    }

    private function verifiedThree(RunFileSearch $p): bool
    {
        if ($p->error_code !== self::CLOSED_THREE) {
            return false;
        }
        try {
            $receipt = $this->receiptThree($p);
            $snapshot = json_decode($this->read('inspect.json', 3), true, 64, JSON_THROW_ON_ERROR);
            $this->need($p->operations()->count() === $snapshot['canonical']['operation_rows'] + 3 * count($receipt['steps']));
            foreach ($receipt['steps'] as $i => $step) {
                $root = $p->operations()->whereNull('intent_id')->where('request_fingerprint', $this->importFingerprint($i, 3))->sole();
                $this->need($root->kind->value === $this->kindThree($step, $snapshot['store'])
                    && $root->remote_resource_name === $step['resource'] && $root->observations()->count() === 2
                    && $root->observations()->where('state', 'dispatched')->count() === 1
                    && $root->observations()->where('state', 'confirmed')->where('http_status', $step['status'])
                        ->where('error_code', 'administrative_evidence_imported')->count() === 1);
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array<string,mixed> $step */
    private function kindThree(array $step, string $store): string
    {
        return $step['kind'] === 'LIST' ? 'list_documents' : (($step['kind'] === 'DELETE' ? 'delete_' : 'get_')
            .($step['resource'] === $store ? 'store' : 'document'));
    }

    private function closeThree(string $digest, string $confirmation): void
    {
        $this->need(preg_match('/\A[0-9a-f]{64}\z/', $digest) === 1 && $confirmation === 'CLOSE-RUN-3:'.$digest
            && hash_equals($digest, hash('sha256', $this->read('closure.json', 3))));
        if (! app()->environment('testing')) {
            $this->need(PHP_SAPI === 'cli' && PHP_OS_FAMILY === 'Linux'
                && (posix_getpwuid(posix_geteuid())['name'] ?? null) === 'stateoftheart-worker');
            SystemdWorkerBoundary::assertStopped(3, false);
            SystemdWorkerBoundary::assertStopped(3, true);
        }
        $reference = RunFileSearch::query()->findOrFail(3);
        app(FileSearchProviderLock::class)->exclusive($reference->provider_project_key, function (): void {
            DB::transaction(function (): void {
                $run = AnalysisRun::query()->findOrFail(3);
                Project::query()->whereKey($run->project_id)->lockForUpdate()->firstOrFail();
                AnalysisRun::query()->whereKey(3)->lockForUpdate()->firstOrFail();
                $p = RunFileSearch::query()->whereKey(3)->lockForUpdate()->firstOrFail();
                $control = $p->providerControl()->lockForUpdate()->firstOrFail();
                RunScientificProcessing::query()->whereKey(3)->lockForUpdate()->firstOrFail();
                $receipt = $this->receiptThree($p);
                if ($this->verifiedThree($p)) {
                    return;
                }
                $this->need($p->error_code === null && $control->busy_token === null && $control->pause_code === null
                    && ! DB::table('jobs')->whereIn('queue', ['file-search-trial-3', 'scientific-trial-3'])->exists());
                $snapshot = json_decode($this->read('inspect.json', 3), true, 64, JSON_THROW_ON_ERROR);
                $this->need($p->operations()->count() === $snapshot['canonical']['operation_rows']);
                foreach ($receipt['steps'] as $i => $step) {
                    $id = null;
                    foreach ($snapshot['documents'] as $document) {
                        if ($document['name'] === $step['resource']) {
                            $id = $document['run_document_id'];
                        }
                    }
                    $base = ['run_id' => 3, 'run_document_id' => $id, 'subject_key' => $id === null ? 'store' : 'document:'.$id,
                        'kind' => $this->kindThree($step, $snapshot['store']), 'remote_store_name' => $snapshot['store'],
                        'remote_resource_name' => $step['resource'], 'request_fingerprint' => $this->importFingerprint($i, 3),
                        'error_code' => 'administrative_evidence_imported'];
                    $root = (new FileSearchOperation)->forceFill([...$base, 'event_key' => (string) Str::uuid(), 'state' => 'prepared']);
                    $root->save();
                    foreach (['dispatched', 'confirmed'] as $state) {
                        (new FileSearchOperation)->forceFill([...$base, 'event_key' => (string) Str::uuid(), 'intent_id' => $root->id,
                            'state' => $state, 'http_status' => $state === 'confirmed' ? $step['status'] : null])->save();
                    }
                }
                // The only historical-row change is the explicit administrative marker.
                // No normal-cleanup completion, cut B, revocation, science stop, refunds or timestamp renewal.
                $p->timestamps = false;
                $p->forceFill(['error_code' => self::CLOSED_THREE])->save();
                $lastStep = $receipt['steps'][array_key_last($receipt['steps'])];
                $next = CarbonImmutable::parse(DB::selectOne('select clock_timestamp() as instant')->instant)->addSeconds(20)
                    ->max(CarbonImmutable::parse($lastStep['ended_at'])->addSeconds(20));
                $currentNext = $control->getAttribute('next_request_at');
                $control->forceFill(['next_request_at' => $currentNext === null ? $next : CarbonImmutable::parse($currentNext)->max($next)])->save();
                $this->need($this->verifiedThree($p->fresh()));
            });
        });
    }
}
