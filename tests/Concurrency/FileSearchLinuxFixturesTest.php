<?php

use App\Services\FileSearch\FileSearchAdmission;
use App\Services\FileSearch\FileSearchDocumentClock;
use App\Services\FileSearch\FileSearchTrialWorker;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use Tests\Support\InventorySimulationClock;
use Tests\TestCase;

require_once __DIR__.'/../Support/file_search_linux_fixtures.php';

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

beforeEach(fn () => linuxConfigureFixture());
afterEach(function () {
    Date::setTestNow(null);
    Carbon::setTestNow(null);
});

test('Linux operational fixtures reach genuine canonical checkpoints with fakes and preserve linked cuts', function (string $kind) {
    [$p, $authorization, $prefix, $descriptor] = linuxTrial();
    $scientific = $p->run->getAttributes();
    linuxTarget($p, $authorization, $descriptor, $kind);
    $fixture = json_decode(file_get_contents($descriptor), true, 32, JSON_THROW_ON_ERROR);
    expect($fixture['target_kind'])->toBe($kind)->and(config('file_search.allow_real'))->toBeFalse();
    if ($kind === 'start_upload') {
        expect($p->fresh()->remote_store_name)->toBe('fileSearchStores/synthetic-linux')
            ->and($p->documents()->where('status', 'pending')->count())->toBe(5);
    } else {
        expect(Storage::disk('local')->exists('private/file-search-trials/'.$p->run_id.'/cut-A.json'))->toBeTrue();
    }
    if ($kind === 'delete_store') {
        app(FileSearchTrialWorker::class)->within($authorization, 'synthetic-operator', function () use ($p) {
            $clock = app(FileSearchDocumentClock::class);
            expect($clock)->toBeInstanceOf(InventorySimulationClock::class);
            for ($i = 0; $i < 2; $i++) {
                linuxDue($p, $clock);
                app(FileSearchAdmission::class)->cleanup($p->run->project->user, $p->run_id, true, true);
            }
            $a = json_decode(Storage::disk('local')->get('private/file-search-trials/'.$p->run_id.'/cut-A.json'), true);
            $b = json_decode(Storage::disk('local')->get('private/file-search-trials/'.$p->run_id.'/cut-B.json'), true);
            expect($b['evidence']['previous_sha256'])->toBe($a['sha256'])
                ->and($b['evidence']['phase'])->toBe('revoked')
                ->and(count($b['evidence']['used']))->toBe(37);
        });
    }
    expect($p->run->fresh()->getAttributes())->toEqual($scientific);
})->with(['start_upload', 'delete_document', 'delete_store']);
