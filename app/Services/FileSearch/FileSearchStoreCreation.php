<?php

namespace App\Services\FileSearch;

use App\Actions\RequestFileSearchPreparation;
use App\Models\FileSearchOperation;
use App\Models\RunFileSearch;
use App\Services\Analysis\AnalysisConfiguration;
use Throwable;

final class FileSearchStoreCreation
{
    public function __construct(private FileSearchProviderLock $locks, private FileSearchAdmission $admission, private RequestFileSearchPreparation $requests) {}

    public function handle(int $runId): bool
    {
        FileSearchSimulation::assertEnabled();
        FileSearchTrial::entry($runId);
        $preparation = RunFileSearch::query()->find($runId);
        if ($preparation === null || $preparation->remote_store_name !== null || $preparation->getAttribute('next_action_at') === null
            || ! in_array($preparation->preparation_status->value, ['pending', 'preparing'], true)) {
            return false;
        }
        try {
            $owner = $preparation->run->project->user;
            // Recheck immutable selection and complete private originals outside SQL transactions.
            $this->requests->handle($owner, $preparation->run);

            return $this->locks->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($owner, $preparation): bool {
                if (! $this->admission->recoverAbandoned($owner, $preparation->run_id, $lease)) {
                    return false;
                }
                $claim = $this->admission->claim($owner, $preparation->run_id, $lease);
                $configuration = AnalysisConfiguration::validate($preparation->run->configuration_snapshot);
                $gateway = new FileSearchGateway($configuration['indexing_profile'], $preparation->run_id);
                try {
                    $this->admission->verify($owner, $claim, $lease);
                    FileSearchSimulation::assertEnabled();
                    FileSearchTrial::entry($preparation->run_id);
                    $this->admission->recordDispatchBarrier($owner, $claim, $lease, authorized: true, simulation: true);
                    $this->admission->verify($owner, $claim, $lease);
                    FileSearchSimulation::assertEnabled();
                    FileSearchTrial::entry($preparation->run_id);
                } catch (Throwable) {
                    // A barrier commit may have an unknown local outcome. Never call HTTP
                    // after any commit error, and never interpret that error as rollback.
                    try {
                        $this->admission->quarantine($owner, $claim, $lease);
                    } catch (Throwable) {
                        // Prepared work remains recoverable; a dispatched root forbids resend.
                    }

                    return false;
                }
                $received = null;
                $failure = null;
                try {
                    // No PostgreSQL transaction spans the approved gateway's single invocation.
                    $received = $gateway->createStore('soa-'.$preparation->correlation_key);
                } catch (FileSearchException $exception) {
                    $failure = $exception;
                } catch (Throwable) {
                    $failure = new FileSearchException(FileSearchFailure::Transport, outcomeUncertain: true);
                }
                try {
                    $this->admission->resolve($owner, $claim, $lease, $received, $failure);

                    return $received !== null;
                } catch (Throwable) {
                    try {
                        // Reread after an ambiguous local commit; never repeat the gateway.
                        if ($received !== null && $this->confirmed($claim, $received)) {
                            return true;
                        }
                        $this->admission->quarantine($owner, $claim, $lease, $received);
                    } catch (Throwable) {
                        // Durable dispatched + occupied permit still fail closed if SQL is down.
                    }

                    return false;
                }
            });
        } catch (Throwable) {
            // Do not let Laravel log SQL bindings, private paths or original exceptions.
            throw new FileSearchCoordinationException('store_preparation_blocked');
        }
    }

    public function recover(int $runId, bool $rearm = false): bool
    {
        FileSearchSimulation::assertEnabled();
        FileSearchTrial::entry($runId);
        try {
            $preparation = RunFileSearch::query()->findOrFail($runId);
            $owner = $preparation->run->project->user;
            $this->requests->handle($owner, $preparation->run);
            $scheduled = $this->locks->exclusive($preparation->getAttribute('provider_project_key'), function ($lease) use ($owner, $runId, $rearm): bool {
                $this->admission->recoverAbandoned($owner, $runId, $lease);

                return $this->admission->scheduleRecovery($owner, $runId, $lease, $rearm);
            });
            if ($scheduled) {
                // Release physical exclusion before dispatch, including a synchronous queue.
                LocalPreparationWork::dispatch($runId);
            }

            return $scheduled;
        } catch (Throwable) {
            // A bounded recovery batch skips blocked candidates without exposing details.
            return false;
        }
    }

    private function confirmed(#[\SensitiveParameter] FileSearchClaim $claim, #[\SensitiveParameter] RemoteStore $store): bool
    {
        return RunFileSearch::query()->whereKey($claim->runId)->where('remote_store_name', $store->name)->exists()
            && FileSearchOperation::query()->where('intent_id', $claim->intentId)->where('run_id', $claim->runId)
                ->where('state', 'confirmed')->where('remote_store_name', $store->name)->exists();
    }
}
