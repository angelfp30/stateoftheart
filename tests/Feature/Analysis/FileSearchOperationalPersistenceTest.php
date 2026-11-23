<?php

use App\Enums\AnalysisRunStatus;
use App\Models\FileSearchProviderControl;
use App\Models\User;
use App\Services\FileSearch\OperationalPolicy;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FileSearchFixtures;
use Tests\Support\FileSearchOperationalFixtures as Fixtures;

beforeEach(function () {
    Storage::fake('documents', ['throw' => true]);
    Http::preventStrayRequests();
    Http::fake();
    Bus::fake();
});

test('C1 preserves historical preparations and scientific snapshots without side effects', function () {
    $legacy = FileSearchFixtures::preparation();
    $beforeRun = $legacy->run->getAttributes();
    $beforeDocuments = $legacy->run->runDocuments->map->getAttributes()->all();
    foreach (['provider_project_key', 'requested_at', 'execution_policy_snapshot', 'lease_token', 'verification_checkpoint'] as $key) {
        expect($legacy->fresh()->getAttribute($key))->toBeNull();
    }
    $legacy->touch();
    expect($legacy->run->fresh()->getAttributes())->toBe($beforeRun)
        ->and($legacy->run->runDocuments()->get()->map->getAttributes()->all())->toBe($beforeDocuments);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('different owners share one provider control without sharing preparation identities', function () {
    $control = Fixtures::control();
    $first = Fixtures::preparation($control);
    $second = Fixtures::preparation($control);
    expect($first->requester->id)->not->toBe($second->requester->id)
        ->and($first->providerControl->getKey())->toBe($second->providerControl->getKey())
        ->and($control->preparations()->count())->toBe(2)
        ->and($first->run->status)->toBe(AnalysisRunStatus::Queued)
        ->and($first->run->started_at)->toBeNull()
        ->and($first->operations()->count())->toBe(0);
    config(['file_search.api_key' => 'synthetic-rotated-key']);
    expect(FileSearchProviderControl::count())->toBe(1);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('operational requests are immutable and do not inherit later configuration', function () {
    $preparation = Fixtures::preparation();
    config(['file_search.operational_policy' => OperationalPolicy::defaults()]);
    expect(OperationalPolicy::validate($preparation->fresh()->execution_policy_snapshot))->toBe(Fixtures::policy());
    foreach (['provider_project_key' => 'projects/99', 'requested_by_user_id' => User::factory()->create()->id, 'requested_at' => now()->addSecond(), 'execution_policy_snapshot' => OperationalPolicy::defaults()] as $field => $value) {
        $current = $preparation->fresh();
        $current->setAttribute($field, $value);
        expect(fn () => $current->save())->toThrow(LogicException::class);
    }
});

test('operational metadata cannot be partially attached or attached to disabled v2 history', function () {
    $legacy = FileSearchFixtures::preparation();
    $legacy->next_action_at = now();
    expect(fn () => $legacy->save())->toThrow(LogicException::class);
    $legacy = $legacy->fresh();
    $legacy->forceFill(['provider_project_key' => Fixtures::control()->getKey(), 'requested_by_user_id' => $legacy->run->project->user_id, 'requested_at' => now(), 'execution_policy_snapshot' => Fixtures::policy()]);
    expect(fn () => $legacy->save())->toThrow(LogicException::class);
});

test('provider models guard mass assignment identity deletion and client policies', function () {
    expect(fn () => new FileSearchProviderControl(['provider_project_key' => 'projects/1']))->toThrow(MassAssignmentException::class);
    $preparation = Fixtures::preparation();
    $control = $preparation->providerControl;
    $owner = $preparation->requester;
    $stranger = User::factory()->create();
    foreach ([$owner, $stranger] as $user) {
        expect(Gate::forUser($user)->allows('viewAny', FileSearchProviderControl::class))->toBeFalse()
            ->and(Gate::forUser($user)->allows('create', FileSearchProviderControl::class))->toBeFalse();
        foreach (['view', 'update', 'delete'] as $ability) {
            expect(Gate::forUser($user)->allows($ability, $control))->toBeFalse();
        }
    }
    expect(Gate::forUser($owner)->allows('view', $preparation))->toBeTrue()
        ->and(Gate::forUser($stranger)->inspect('view', $preparation)->status())->toBe(404);
    foreach (['prepare', 'resume', 'cleanup', 'update', 'delete'] as $ability) {
        expect(Gate::forUser($owner)->allows($ability, $preparation))->toBeFalse();
    }
    expect(fn () => $control->delete())->toThrow(LogicException::class);
    $control->provider_project_key = 'projects/999';
    expect(fn () => $control->save())->toThrow(LogicException::class);
});

test('checkpoint is encrypted authenticated bounded and excluded from serialization', function () {
    $preparation = Fixtures::preparation();
    $checkpoint = Fixtures::checkpoint();
    $checkpoint['seen_run_document_ids'] = [$preparation->documents()->first()->run_document_id];
    $preparation->verification_checkpoint = $checkpoint;
    $preparation->save();
    $raw = DB::table('run_file_search')->where('run_id', $preparation->run_id)->value('verification_checkpoint');
    expect($raw)->not->toContain($checkpoint['next_page_token'])
        ->and(strlen($raw))->toBeLessThanOrEqual(32768)
        ->and($preparation->fresh()->verification_checkpoint)->toBe($checkpoint);
    foreach ([$preparation->toArray(), $preparation->providerControl->toArray()] as $serialized) {
        foreach (['verification_checkpoint', 'lease_token', 'busy_token', 'provider_project_key', 'execution_policy_snapshot', 'policy_snapshot'] as $field) {
            expect($serialized)->not->toHaveKey($field);
        }
    }
    DB::table('run_file_search')->where('run_id', $preparation->run_id)->update(['verification_checkpoint' => 'tampered-ciphertext']);
    expect(fn () => $preparation->fresh()->verification_checkpoint)->toThrow(LogicException::class);
});

test('checkpoint membership and page policy are checked before persistence', function () {
    $preparation = Fixtures::preparation();
    foreach ([['seen_run_document_ids' => [PHP_INT_MAX]], ['next_position' => 7], ['page_count' => 11]] as $changes) {
        $current = $preparation->fresh();
        $current->verification_checkpoint = array_replace(Fixtures::checkpoint(), $changes);
        expect(fn () => $current->save())->toThrow(LogicException::class);
    }
    expect($preparation->fresh()->verification_checkpoint)->toBeNull();
});

test('invalid checkpoint assignment fails closed at save without leaking through Laravel setter traces', function () {
    $preparation = Fixtures::preparation();
    $secret = 'synthetic-checkpoint-trace-capability';
    $previous = ini_set('zend.exception_ignore_args', '0');
    try {
        $preparation->forceFill(['verification_checkpoint' => ['next_page_token' => $secret]]);
        try {
            $preparation->save();
            test()->fail('Invalid checkpoint was persisted.');
        } catch (LogicException $exception) {
            expect($exception->getMessage().$exception->getTraceAsString().json_encode($exception->getTrace()))->not->toContain($secret)
                ->and($exception->getPrevious())->toBeNull();
        }
        expect($preparation->fresh()->verification_checkpoint)->toBeNull();
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }
});

test('permit associations require scope intent root and the exact run lease', function () {
    $preparation = Fixtures::preparation();
    $intent = FileSearchFixtures::intent($preparation);
    $token = (string) Str::uuid();
    $preparation->forceFill(['lease_token' => $token, 'lease_expires_at' => now()->addMinutes(5)])->save();
    $control = $preparation->providerControl;
    $control->forceFill(['busy_run_id' => $preparation->run_id, 'busy_intent_id' => $intent->id, 'busy_token' => $token, 'busy_since' => now()])->save();
    expect($control->busyPreparation->run_id)->toBe($preparation->run_id)
        ->and($control->busyIntent->id)->toBe($intent->id);
    $control->busy_token = (string) Str::uuid();
    expect(fn () => $control->save())->toThrow(LogicException::class);
});
