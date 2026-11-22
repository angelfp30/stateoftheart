<?php

use App\Actions\CreateAnalysisRun;
use App\Enums\AnalysisRunStatus;
use App\Models\RunFileSearch;
use App\Services\Analysis\AnalysisConfiguration;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\AnalysisRunFixtures as Fixtures;

beforeEach(fn () => Storage::fake('documents', ['throw' => true]));

test('v1 stays exactly compatible and v2 defaults disable both capabilities', function () {
    $v1 = AnalysisConfiguration::defaults();
    expect(AnalysisConfiguration::validate($v1))->toBe($v1)
        ->and($v1['schema_version'])->toBe(1)->and($v1)->not->toHaveKey('indexing_enabled');
    expect(AnalysisConfiguration::validate(array_replace($v1, ['schema_version' => '1'])))->toBe($v1);
    $v2 = AnalysisConfiguration::defaults(2);
    expect(AnalysisConfiguration::validate($v2))->toBe($v2)
        ->and($v2['indexing_enabled'])->toBeFalse()->and($v2['processing_enabled'])->toBeFalse()
        ->and($v2['indexing_profile']['embedding_model'])->toBe('models/gemini-embedding-2')
        ->and($v2['indexing_profile']['chunking'])->toBe('provider_default')
        ->and(config('file_search.allow_real'))->toBeFalse();
});

test('v2 freezes its normalized profile and explicit permission without side effects', function () {
    Bus::fake();
    $project = Fixtures::project();
    $key = (string) Str::uuid();
    $configuration = AnalysisConfiguration::defaults(2);
    $configuration['indexing_enabled'] = true;
    $configuration['indexing_profile'] = array_reverse($configuration['indexing_profile'], true);
    $configuration['indexing_profile']['limits'] = array_reverse($configuration['indexing_profile']['limits'], true);
    $action = app(CreateAnalysisRun::class);
    $run = $action->handle($project->user, $project, Fixtures::ids($project), $key, $configuration);
    $expected = AnalysisConfiguration::validate($configuration);
    config(['file_search.profile.embedding_model' => 'changed-later']);
    expect(AnalysisConfiguration::validate($run->fresh()->configuration_snapshot))->toBe($expected)
        ->and($run->status)->toBe(AnalysisRunStatus::Queued)
        ->and($run->started_at)->toBeNull()
        ->and($action->handle($project->user, $project, Fixtures::ids($project), $key, array_reverse($configuration, true))->id)->toBe($run->id)
        ->and(RunFileSearch::count())->toBe(0);
    $configuration['indexing_profile']['limits']['request_timeout_seconds'] = 30;
    expect(fn () => $action->handle($project->user, $project, Fixtures::ids($project), $key, $configuration))->toThrow(ValidationException::class);
    $run->configuration_snapshot = $configuration;
    expect(fn () => $run->save())->toThrow(LogicException::class);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('v2 rejects unsupported sensitive or malformed settings', function (string $path, mixed $value) {
    $configuration = AnalysisConfiguration::defaults(2);
    data_set($configuration, $path, $value);
    expect(fn () => AnalysisConfiguration::validate($configuration))->toThrow(ValidationException::class);
})->with([
    ['schema_version', 3], ['schema_version', '2'], ['indexing_enabled', 'false'], ['indexing_enabled', 1],
    ['processing_enabled', true], ['processing_enabled', 'false'], ['api_key', 'synthetic-secret'],
    ['indexing_profile.version', 2], ['indexing_profile.api_version', 'v1'],
    ['indexing_profile.embedding_model', 'models/gemini-embedding-001'],
    ['indexing_profile.chunking', 'automatic_ocr'], ['indexing_profile.api_key', 'synthetic-secret'],
    ['indexing_profile.upload_session', 'https://example.invalid/session'],
    ['indexing_profile.limits.request_timeout_seconds', 46],
    ['indexing_profile.limits.connect_timeout_seconds', 0],
    ['indexing_profile.limits.max_response_bytes', 2097153],
    ['indexing_profile.limits.max_response_bytes', 0],
    ['indexing_profile.limits.extra', 1], ['indexing_profile.limits.request_timeout_seconds', 5],
]);

test('v2 requires its complete profile and v1 cannot acquire indexing permission', function () {
    $v2 = AnalysisConfiguration::defaults(2);
    foreach (['indexing_enabled', 'indexing_profile'] as $field) {
        $configuration = $v2;
        unset($configuration[$field]);
        expect(fn () => AnalysisConfiguration::validate($configuration))->toThrow(ValidationException::class);
    }
    $v1 = AnalysisConfiguration::defaults();
    $v1['indexing_enabled'] = true;
    expect(fn () => AnalysisConfiguration::validate($v1))->toThrow(ValidationException::class);
    $run = Fixtures::run(Fixtures::project());
    expect(fn () => (new RunFileSearch)->forceFill(['run_id' => $run->id, 'correlation_key' => (string) Str::uuid()])->save())->toThrow(LogicException::class);
});
