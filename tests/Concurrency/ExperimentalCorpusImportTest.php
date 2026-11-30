<?php

use App\Actions\Fortify\CreateNewUser;
use App\Models\AnalysisRun;
use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use App\Services\Operations\ExperimentalCorpusFiles;
use App\Services\Operations\SupervisedTrialPacket as Packet;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\PdfFixtureFactory;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

beforeEach(function () {
    Storage::fake('documents', ['throw' => true]);
    $this->owner = User::factory()->create();
    $this->directory = storage_path('app/private/import-test-'.Str::uuid());
    mkdir($this->directory, 0700, true);
    $this->manifest = ['corpus_id' => 'test-'.Str::uuid(), 'title' => 'Synthetic corpus',
        'research_topic' => 'Synthetic comparative research', 'documents' => []];
    for ($i = 1; $i <= 7; $i++) {
        file_put_contents($this->directory.'/D'.$i.'.pdf', PdfFixtureFactory::scientificText('Synthetic article '.$i));
        $this->manifest['documents'][] = ['file' => 'D'.$i.'.pdf', 'bibliographic_metadata' => ['title' => 'Article '.$i,
            'authors' => ['Synthetic Author'], 'year' => 2026, 'journal' => 'Synthetic Journal', 'doi' => '10.1234/synthetic'.$i]];
    }
    $this->claim = storage_path('app/private/corpus-imports/'.hash('sha256', $this->owner->id.':'.$this->manifest['corpus_id']));
    $this->arguments = ['manifest' => $this->directory.'/manifest.json', '--owner' => $this->owner->id, '--from' => $this->directory];
});
afterEach(function () {
    app('files')->deleteDirectory($this->directory);
    if (is_dir($this->claim)) {
        app('files')->deleteDirectory($this->claim);
    }
});

test('private import uses real PDF inspection metadata and canonical hashes without analysis or HTTP', function () {
    file_put_contents($this->arguments['manifest'], Packet::json($this->manifest));
    expect(Artisan::call('documents:import-corpus', $this->arguments))->toBe(0);
    $receipt = Packet::read($this->claim.'/ingestion.json');
    expect($receipt['owner_id'])->toBe($this->owner->id)->and($receipt['state'])->toBe('complete');
    expect($receipt['documents'])->toHaveCount(7)->and(Project::count())->toBe(1)->and(Document::count())->toBe(7);
    foreach ($receipt['documents'] as $i => $entry) {
        $document = Document::findOrFail($entry['document_id']);
        expect($entry['sha256'])->toBe(hash_file('sha256', $this->directory.'/D'.($i + 1).'.pdf'));
        expect($entry['bytes'])->toBe(filesize($this->directory.'/D'.($i + 1).'.pdf'));
        expect($document->pdf_structure_status->value)->toBe('valid_by_local_parser');
        expect($document->bibliographic_metadata)->toEqual($this->manifest['documents'][$i]['bibliographic_metadata']);
        Storage::disk('documents')->assertExists($document->private_path);
    }
    expect($receipt['corpus_bytes'])->toBe(array_sum(array_column($receipt['documents'], 'bytes')));
    expect(AnalysisRun::count())->toBe(0);
    expect(Artisan::call('documents:import-corpus', $this->arguments))->toBe(1)->and(Project::count())->toBe(1);
    Http::assertNothingSent();
});

test('import rejects traversal malformed bibliography duplicate originals and wrong cardinality before project creation', function (string $fault) {
    if ($fault === 'traversal') {
        $this->manifest['documents'][0]['file'] = '../D1.pdf';
    } elseif ($fault === 'metadata') {
        $this->manifest['documents'][0]['bibliographic_metadata']['year'] = '2026';
    } elseif ($fault === 'duplicate') {
        copy($this->directory.'/D1.pdf', $this->directory.'/D2.pdf');
    } else {
        array_pop($this->manifest['documents']);
    }
    file_put_contents($this->arguments['manifest'], Packet::json($this->manifest));
    expect(Artisan::call('documents:import-corpus', $this->arguments))->toBe(1);
    expect(Project::count())->toBe(0)->and(Document::count())->toBe(0)->and(AnalysisRun::count())->toBe(0);
    Http::assertNothingSent();
})->with(['traversal', 'metadata', 'duplicate', 'count']);

test('failed real PDF inspection retains partial progress and blocks blind reimport', function () {
    file_put_contents($this->directory.'/D3.pdf', 'synthetic invalid PDF');
    file_put_contents($this->arguments['manifest'], Packet::json($this->manifest));
    expect(Artisan::call('documents:import-corpus', $this->arguments))->toBe(1);
    expect(Project::count())->toBe(1)->and(Document::count())->toBe(2);
    expect(is_file($this->claim.'/ingestion.json'))->toBeFalse();
    expect(file_get_contents($this->claim.'/progress.jsonl'))->toContain('project_created')->toContain('document_stored');
    expect(Artisan::call('documents:import-corpus', $this->arguments))->toBe(1)->and(Project::count())->toBe(1);
    Http::assertNothingSent();
});

test('normal owner provisioning needs no SMTP and does not bypass email verification', function () {
    Notification::fake();
    $password = Str::random(64);
    $owner = app(CreateNewUser::class)->create(['name' => 'Synthetic CLI owner',
        'email' => 'cli-owner@example.test', 'password' => $password, 'password_confirmation' => $password]);
    expect($owner->id)->toBeGreaterThan(0)->and($owner->email_verified_at)->toBeNull();
    Notification::assertNothingSent();
    Http::assertNothingSent();
});

test('CLI guard refuses the testing database outside testing without creating data', function () {
    file_put_contents($this->arguments['manifest'], Packet::json($this->manifest));
    app()->instance('env', 'production');
    try {
        expect(Artisan::call('documents:import-corpus', $this->arguments))->toBe(1);
        expect(Project::count())->toBe(0)->and(Document::count())->toBe(0);
    } finally {
        app()->instance('env', 'testing');
    }
    Http::assertNothingSent();
});

test('CLI guard rejects an effective database mismatch with a read only identity query', function () {
    $connection = DB::connection();
    $database = $connection->getDatabaseName();
    // Keep the existing testing PDO; only the declared name differs. Never connect elsewhere.
    $connection->setDatabaseName('synthetic_declared_database');
    app()->instance('env', 'production');
    try {
        expect(fn () => ExperimentalCorpusFiles::guard())->toThrow(RuntimeException::class, 'experimental_database_required');
    } finally {
        $connection->setDatabaseName($database);
        app()->instance('env', 'testing');
    }
    expect(Project::count())->toBe(0)->and(Document::count())->toBe(0);
    Http::assertNothingSent();
});
