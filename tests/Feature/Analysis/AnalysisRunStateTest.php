<?php

use App\Actions\TransitionAnalysisRun;
use App\Enums\AnalysisRunStatus as Status;
use App\Models\AnalysisRun;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AnalysisRunFixtures as Fixtures;

beforeEach(fn () => Storage::fake('documents', ['throw' => true]));

function analysisInState(Status $status): AnalysisRun
{
    $run = Fixtures::run(Fixtures::project());
    if ($status === Status::Queued) {
        return $run;
    }
    if (in_array($status, [Status::Running, Status::Interrupted, Status::Completed], true)) {
        $run->transitionTo(Status::Running);
        $run->save();
    }
    if ($status !== Status::Running) {
        $run->transitionTo($status, in_array($status, [Status::Failed, Status::Interrupted], true) ? 'technical_failure' : null);
        $run->save();
    }

    return $run;
}

$pairs = [];
foreach (Status::cases() as $from) {
    foreach (Status::cases() as $to) {
        $pairs[$from->value.' -> '.$to->value] = [$from, $to];
    }
}

test('all state pairs enforce the approved transition matrix', function (Status $from, Status $to) {
    $allowed = [
        'queued' => ['running', 'failed', 'cancelled'],
        'running' => ['interrupted', 'completed', 'failed', 'cancelled'],
        'interrupted' => ['running', 'failed', 'cancelled'],
        'completed' => [], 'failed' => [], 'cancelled' => [],
    ];
    $run = analysisInState($from);
    $before = $run->fresh()->getAttributes();
    $transition = fn () => app(TransitionAnalysisRun::class)->handle($run->project->user, $run, $from, $to, in_array($to, [Status::Failed, Status::Interrupted], true) ? 'technical_failure' : null);
    if (in_array($to->value, $allowed[$from->value], true)) {
        $updated = $transition();
        expect($updated->fresh()->status)->toBe($to);
        if (in_array($to, [Status::Completed, Status::Failed, Status::Cancelled], true)) {
            expect($updated->finished_at)->not->toBeNull();
        }
    } else {
        expect($transition)->toThrow(LogicException::class);
        expect($run->fresh()->getAttributes())->toBe($before);
    }
})->with($pairs);

test('recovery preserves the first start and last interruption and clears the transient error', function () {
    $run = analysisInState(Status::Running);
    $start = $run->started_at->toISOString();
    $this->travel(2)->seconds();
    $action = app(TransitionAnalysisRun::class);
    $run = $action->handle($run->project->user, $run, Status::Running, Status::Interrupted, 'transport_uncertain');
    $interruption = $run->interrupted_at->toISOString();
    $this->travel(2)->seconds();
    $run = $action->handle($run->project->user, $run, Status::Interrupted, Status::Running);
    expect($run->started_at->toISOString())->toBe($start)
        ->and($run->interrupted_at->toISOString())->toBe($interruption)
        ->and($run->error_code)->toBeNull()->and($run->finished_at)->toBeNull();
    $run->started_at = now();
    expect(fn () => $run->save())->toThrow(LogicException::class);
});

test('expected state prevents stale callers from overwriting a winning transition', function () {
    $run = analysisInState(Status::Running);
    $action = app(TransitionAnalysisRun::class);
    $action->handle($run->project->user, $run, Status::Running, Status::Completed);
    expect(fn () => $action->handle($run->project->user, $run, Status::Running, Status::Failed, 'stale_failure'))->toThrow(LogicException::class);
    expect($run->fresh()->status)->toBe(Status::Completed);
});

test('terminal error metadata cannot be rewritten', function () {
    $run = analysisInState(Status::Failed);
    $run->error_code = 'another_failure';
    expect(fn () => $run->save())->toThrow(LogicException::class);
    expect($run->fresh()->error_code)->toBe('technical_failure');
});

test('error codes are required only for failures and interruptions', function () {
    $run = analysisInState(Status::Running);
    foreach ([null, '', 'transport failed', str_repeat('x', 65)] as $error) {
        expect(fn () => $run->transitionTo(Status::Failed, $error))->toThrow(LogicException::class);
    }
    expect(fn () => $run->transitionTo(Status::Completed, 'unexpected'))->toThrow(LogicException::class);
    expect($run->fresh()->status)->toBe(Status::Running);
});
