<?php

use App\Providers\AppServiceProvider;
use App\Services\Analysis\AnalysisPresentation;
use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\FileSearch\FileSearchTrialAuthorization as Authorization;
use App\Services\Operations\SupervisedTrialRuntime as Runtime;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\Support\SupervisedTrialFixtures as F;
use Tests\TestCase;

pest()->extend(TestCase::class);

function supervisedSettings(): array
{
    $plan = F::plan(700);

    return ['version' => 1, 'enabled' => true, 'fpm_verified_release' => str_repeat('a', 40),
        'provider_project_key' => $plan['provider_project_key'], 'policy' => $plan['policy']];
}

test('host approval and public pin do not grant runtime permission or credential access', function () {
    expect(Authorization::operationallyApproved())->toBeTrue()
        ->and(Authorization::authoritySha256())->toBe('fbe3e0798bfcd2a637d0306be83561f3ef8268ea8e051dcecbc8af021001c069');
    config(['file_search.allow_real' => true, 'gemini.api_key' => 'synthetic-cache-key', 'file_search.api_key' => 'synthetic-cache-key']);
    expect(fn () => Authorization::loadReal())->toThrow(FileSearchCoordinationException::class)
        ->and(fn () => app(Runtime::class)->apiKey())->toThrow(FileSearchCoordinationException::class)
        ->and(fn () => app(Runtime::class)->within(fn () => throw new RuntimeException('must_not_execute')))
        ->toThrow(FileSearchCoordinationException::class, 'trial_runtime_environment');
    expect(config('file_search.allow_real'))->toBeFalse()->and(config('gemini.api_key'))->toBe('')
        ->and(config('file_search.api_key'))->toBe('')->and(config('gemini.allow_real'))->toBeFalse();
    Http::assertNothingSent();
});

test('protected policy schema keeps existing limits and requires release specific FPM acknowledgement', function () {
    $settings = supervisedSettings();
    expect(Runtime::validate($settings, str_repeat('a', 40)))->toBe($settings);
    expect($settings['policy']['max_requests_per_preparation'])->toBe(86)
        ->and($settings['policy']['max_requests_per_window'])->toBe(126)
        ->and($settings['policy']['cleanup_request_reserve'])->toBe(40)
        ->and($settings['policy']['max_input_bytes'])->toBe(700);
});

test('protected schema rejects missing invalid stale enabled or expanded values', function (string $fault) {
    $settings = supervisedSettings();
    match ($fault) {
        'disabled' => $settings['enabled'] = false,
        'boolean string' => $settings['enabled'] = 'true',
        'missing' => $settings = [],
        'unverified FPM' => $settings['fpm_verified_release'] = null,
        'stale release' => $settings['fpm_verified_release'] = str_repeat('b', 40),
        'project' => $settings['provider_project_key'] = 'unapproved',
        'bytes' => $settings['policy']['max_input_bytes'] = null,
        'shared capacity' => $settings['policy']['max_requests_per_window'] = 127,
        'pacing' => $settings['policy']['min_request_interval_seconds'] = 1,
        'budget' => $settings['policy']['max_requests_per_preparation'] = 87,
        'secret' => $settings['api_key'] = 'synthetic-secret',
    };
    expect(fn () => Runtime::validate($settings, str_repeat('a', 40)))->toThrow(FileSearchCoordinationException::class);
})->with(['disabled', 'boolean string', 'missing', 'unverified FPM', 'stale release', 'project', 'bytes', 'shared capacity', 'pacing', 'budget', 'secret']);

test('production boot rejects poisoned cache flags keys and web starts without reading protected files', function () {
    $previous = app()->environment();
    app()->instance('env', 'production');
    try {
        config(['file_search.allow_real' => true, 'gemini.allow_real' => true,
            'file_search.api_key' => 'synthetic-old-cache-secret', 'gemini.api_key' => 'synthetic-old-cache-secret']);
        (new AppServiceProvider(app()))->boot();
        expect(config('file_search.allow_real'))->toBeFalse()->and(config('gemini.allow_real'))->toBeFalse()
            ->and(config('file_search.api_key'))->toBe('')->and(config('gemini.api_key'))->toBe('')
            ->and(config('file_search.provider_project_key'))->toBeNull()->and(AnalysisPresentation::canStart())->toBeFalse();
        expect(fn () => app(Runtime::class)->within(fn () => true))->toThrow(FileSearchCoordinationException::class);
        Http::assertNothingSent();
    } finally {
        app()->instance('env', $previous);
    }
});

test('config cache generation in a fresh process never stores an environment key or opt in', function () {
    $relative = 'storage/framework/testing/sota-closed-cache-'.bin2hex(random_bytes(12));
    $root = base_path($relative);
    mkdir($root, 0700);
    $path = $root.'/config.php';
    try {
        $process = new Process([PHP_BINARY, 'artisan', 'config:cache', '--env=testing'], dirname(__DIR__, 2),
            ['APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => $relative.'/config.php', 'GEMINI_API_KEY' => 'synthetic-cache-canary-key',
                'GEMINI_PROBE_ALLOW_REAL' => 'true', 'FILE_SEARCH_ALLOW_REAL' => 'true']);
        $process->setTimeout(30)->run();
        expect($process->getExitCode())->toBe(0); // Avoid printing a subprocess environment or cache.
        $bytes = file_get_contents($path);
        expect($bytes)->not->toContain('synthetic-cache-canary-key');
        $configuration = require $path;
        expect($configuration['file_search']['allow_real'])->toBeFalse()
            ->and($configuration['gemini']['allow_real'])->toBeFalse()
            ->and($configuration['file_search']['api_key'])->toBe('')->and($configuration['gemini']['api_key'])->toBe('')
            ->and($configuration['file_search']['provider_project_key'])->toBeNull();
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
        rmdir($root);
    }
});

test('closed operational actions do not acquire permission or send HTTP', function (string $action) {
    config(['file_search.allow_real' => true, 'gemini.api_key' => 'synthetic-old-key']);
    $this->artisan('file-search:trial-work', ['--operator' => 'stateoftheart-worker', '--action' => $action])
        ->expectsOutputToContain('trial_worker_blocked')->assertFailed();
    expect(config('file_search.allow_real'))->toBeFalse()->and(config('gemini.api_key'))->toBe('');
    Http::assertNothingSent();
})->with(['recover', 'science-recover', 'stop', 'revoke', 'products', 'cut-a', 'cut-b', 'prepare', 'work', 'science-work', 'cleanup']);
