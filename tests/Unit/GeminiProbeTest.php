<?php

use App\Services\Documents\PdfProbe;
use App\Services\Gemini\FileSearchProbe;
use App\Services\Gemini\GeminiClient;
use App\Services\Gemini\GeminiRequestException;
use App\Services\Gemini\ProbeClock;
use App\Services\Gemini\ProbeEvidence;
use App\Services\Gemini\ProbeFixtures;
use App\Services\Gemini\ProbeHttpPacer;
use App\Services\Gemini\ProbeJournal;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

pest()->extend(TestCase::class);

class F21Clock extends ProbeClock
{
    public float $time = 1800000000.0;

    public float $elapsed = 0;

    public bool $advanceMonitoring = false;

    public function now(): float
    {
        return $this->time;
    }

    public function monotonic(): float
    {
        return $this->elapsed;
    }

    public function sleep(float $seconds): void
    {
        $this->time += $seconds;
        if ($this->advanceMonitoring) {
            $this->elapsed += $seconds;
        }
    }
}

beforeEach(function () {
    $this->app->instance(ProbeClock::class, new F21Clock);
    $this->probeRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'f21-'.bin2hex(random_bytes(8));
    config(['gemini.root' => $this->probeRoot, 'gemini.api_key' => 'synthetic-test-key',
        'gemini.allow_real' => false, 'gemini.poll_delay_ms' => 0, 'gemini.interaction_poll_delay_ms' => 0]);
    Http::preventStrayRequests();
});

afterEach(function () {
    $root = realpath($this->probeRoot);
    $temporary = realpath(sys_get_temp_dir());
    if ($root !== false && $temporary !== false && str_starts_with($root, $temporary.DIRECTORY_SEPARATOR.'f21-')) {
        File::deleteDirectory($root);
    }
});

function f21PrepareLegacyFull(): array
{
    // Retain the existing foreground regression scenarios for historical manifests.
    $data = app(FileSearchProbe::class)->execute();
    $data['execution_mode'] = 'foreground';
    f21Save((string) config('gemini.root'), $data);

    return $data;
}

function f21Read(string $root, string $id): array
{
    return json_decode(file_get_contents($root.'/'.$id.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
}

function f21Save(string $root, array $data): void
{
    file_put_contents($root.'/'.$data['id'].'/manifest.json', json_encode($data, JSON_THROW_ON_ERROR));
}

function f21FailedIsolationRun(): array
{
    $data = app(FileSearchProbe::class)->execute();
    config(['gemini.allow_real' => true]);
    $deleted = false;
    f21Provider(function (Request $request) use (&$deleted) {
        if ($request->method() === 'DELETE' && str_ends_with($request->url(), '/v1/interactions/v1_isolation-A')) {
            $deleted = true;
        }
        if (! $deleted && $request->method() === 'GET' && str_ends_with($request->url(), '/v1/interactions/v1_isolation-A')) {
            return Http::response(['id' => 'v1_isolation-A', 'model' => 'gemini-4-hydrogen', 'status' => 'failed',
                'errors' => [['code' => 'RESOURCE_EXHAUSTED', 'message' => 'Synthetic quota failure']]]);
        }

        return null;
    }, observed: true);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);

    return f21Read((string) config('gemini.root'), $data['id']);
}

function f21AcceptFailure(array $data): array
{
    return app(FileSearchProbe::class)->execute($data['id'], acceptFailure: 'isolation-A',
        failureConfirmation: 'ACCEPT-FAILURE:'.$data['id'].':isolation-A', actor: 'Test operator',
        reason: 'Accept this terminal technical failure without repeating its generation.');
}

function f21PartialCandidate(bool $acceptSecond = true): array
{
    $data = app(FileSearchProbe::class)->execute();
    config(['gemini.allow_real' => true]);
    $deleted = [];
    f21Provider(function (Request $request) use (&$deleted) {
        $id = basename(parse_url($request->url(), PHP_URL_PATH));
        if ($request->method() === 'DELETE') {
            $deleted[$id] = true;
        }
        if ($request->method() !== 'GET' || isset($deleted[$id])) {
            return null;
        }
        if (in_array($id, ['v1_isolation-A', 'v1_json-encoding'], true)) {
            return Http::response(['id' => $id, 'model' => 'gemini-4-hydrogen', 'status' => 'failed',
                'errors' => [['code' => 'RESOURCE_EXHAUSTED', 'message' => 'Synthetic quota failure']]]);
        }
        if (in_array($id, ['v1_scan', 'v1_encoding', 'v1_table'], true)) {
            $table = $id === 'v1_table';

            return Http::response(['id' => $id, 'model' => 'gemini-4-hydrogen', 'status' => 'completed',
                'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => $table ? '267.' : 'NOT_FOUND',
                    'annotations' => $table ? [['type' => 'file_citation', 'file_name' => 'fileSearchStores/probe-a/documents/table',
                        'source' => 'Cohort Participants North 143 South 267', 'page_number' => 1]] : []]]]],
                'usage' => ['total_input_tokens' => 100, 'total_output_tokens' => 12, 'total_thought_tokens' => 4, 'total_tool_use_tokens' => 0]]);
        }

        return null;
    }, observed: true);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    f21AcceptFailure(f21Read((string) config('gemini.root'), $data['id']));
    foreach (['isolation-B', 'absent', 'json-table'] as $query) {
        $stage = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], step: true);
        expect($stage['results'])->toHaveKey($query);
    }
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], step: true))->toThrow(RuntimeException::class);
    $candidate = f21Read((string) config('gemini.root'), $data['id']);

    return $acceptSecond ? f21AcceptSecondFailure($candidate) : $candidate;
}

function f21AcceptSecondFailure(array $data): array
{
    return app(FileSearchProbe::class)->execute($data['id'], acceptFailure: 'json-encoding',
        failureConfirmation: 'ACCEPT-FAILURE:'.$data['id'].':json-encoding', actor: 'responsable-F2.1',
        reason: 'cierre parcial del experimento por segundo RESOURCE_EXHAUSTED, sin repetir la generación.');
}

function f21ClosePartial(array $data): array
{
    return app(FileSearchProbe::class)->execute($data['id'], closePartial: 'CLOSE-PARTIAL:'.$data['id'],
        actor: 'responsable-F2.1', reason: 'Cierre parcial; json-last-page no se ejecuta por decisión del responsable.');
}

/** Entire fake provider; an unrecognized request fails instead of reaching the network. */
function f21Provider(?Closure $intercept = null, string $profile = 'full', bool $observed = false): void
{
    $stores = [];
    $deleted = [];
    $uploads = [];
    $documents = [];
    $query = 0;
    $interactions = [];
    $questions = app(FileSearchProbe::class)->questions($profile);
    Http::fake(function (Request $request) use (&$stores, &$deleted, &$uploads, &$documents, &$query, &$interactions, $questions, $intercept, $observed) {
        if ($intercept !== null && ($response = $intercept($request)) !== null) {
            return $response;
        }
        $path = parse_url($request->url(), PHP_URL_PATH);
        if (str_starts_with($path, '/v1beta/models/')) {
            return Http::response(['name' => 'models/'.basename($path)]);
        }
        if ($path === '/v1beta/fileSearchStores' && $request->method() === 'POST') {
            $slot = count($stores) === 0 ? 'a' : 'b';
            $name = 'fileSearchStores/probe-'.$slot;
            $stores[$name] = ['name' => $name, 'displayName' => $request['displayName']];

            return Http::response($stores[$name]);
        }
        if (str_starts_with($path, '/upload/')) {
            preg_match('~fileSearchStores/(probe-[ab])~', $path, $matches);
            $store = 'fileSearchStores/'.$matches[1];
            if ($request->hasHeader('X-Goog-Upload-Protocol', 'resumable')) {
                $name = $request['displayName'];
                $uploads[$name] = $store;

                return Http::response('', 200, ['x-goog-upload-url' => 'https://generativelanguage.googleapis.com'.$path.'?upload_id='.$name]);
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $params);
            $name = $params['upload_id'];
            expect($request->body())->toBe((new ProbeFixtures)->all()[$name]['bytes']);
            $document = $store.'/documents/'.$name;
            $documents[$document] = ['name' => $document, 'state' => 'STATE_ACTIVE'];

            return Http::response(['name' => $store.'/upload/operations/'.$name, 'done' => false]);
        }
        if (str_contains($path, '/operations/')) {
            $name = basename($path);

            return Http::response(['name' => substr($path, strlen('/v1beta/')), 'done' => true,
                'response' => ['documentName' => $uploads[$name].'/documents/'.$name]]);
        }
        if (str_ends_with($path, '/documents')) {
            $store = substr($path, strlen('/v1beta/'), -strlen('/documents'));

            return Http::response(['documents' => array_values(array_filter($documents, fn ($item) => str_starts_with($item['name'], $store.'/documents/')))]);
        }
        if (str_contains($path, '/documents/')) {
            $name = substr($path, strlen('/v1beta/'));
            if ($request->method() === 'DELETE') {
                expect($request['force'])->toBe('true');
                unset($documents[$name]);

                return Http::response([], 200);
            }

            return isset($documents[$name]) ? Http::response($documents[$name]) : Http::response([], 404);
        }
        if ($path === '/v1/interactions') {
            $question = $questions[$query++];
            expect($request['store'])->toBe(($request['background'] ?? false) === true)
                ->and($request['tools'])->toHaveCount(1)
                ->and($request['tools'][0]['file_search_store_names'])->toBe(['fileSearchStores/probe-'.strtolower($question['store'])])
                ->and($request->url())->not->toContain('synthetic-test-key')
                ->and($request->hasHeader('x-goog-api-key', 'synthetic-test-key'))->toBeTrue();
            if ($question['structured']) {
                expect($request['response_format']['mime_type'])->toBe('application/json');
            }
            $annotation = $question['fixture'] === null ? [] : [['type' => 'file_citation',
                'file_name' => 'fileSearchStores/probe-'.strtolower($question['store']).'/documents/'.$question['fixture'],
                'source' => 'Synthetic source: '.$question['expected'], 'page_number' => $question['page']]];
            $text = $question['structured'] ? json_encode(['answer' => $question['expected']], JSON_UNESCAPED_UNICODE) : $question['expected'];

            if ($observed && $question['id'] === 'last-page') {
                $body = f21ObservedResponse();
            } else {
                $body = ['status' => 'completed', 'model' => 'gemini-4-hydrogen',
                    'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => $text, 'annotations' => $annotation]]]],
                    'usage' => ['total_input_tokens' => 100, 'total_output_tokens' => 12, 'total_thought_tokens' => 4, 'total_tool_use_tokens' => 0]];
            }
            if (($request['background'] ?? false) === true) {
                expect($request['background'])->toBeTrue();
                $body['id'] = 'v1_'.$question['id'];
                $interactions[$body['id']] = $body;

                return Http::response(['id' => $body['id'], 'status' => 'in_progress', 'model' => 'gemini-4-hydrogen']);
            }

            return Http::response($body);
        }
        if (str_starts_with($path, '/v1/interactions/')) {
            $id = basename($path);
            if ($request->method() === 'DELETE') {
                unset($interactions[$id]);

                return Http::response([]);
            }

            return isset($interactions[$id]) ? Http::response($interactions[$id]) : Http::response([], 404);
        }
        $name = substr($path, strlen('/v1beta/'));
        if (isset($stores[$name])) {
            if ($request->method() === 'DELETE') {
                expect($request['force'])->toBe('false');
                expect(array_filter($documents, fn ($item) => str_starts_with($item['name'], $name.'/documents/')))->toBeEmpty();
                $deleted[$name] = true;

                return Http::response([], 200);
            }

            return isset($deleted[$name]) ? Http::response([], 404) : Http::response($stores[$name]);
        }
        throw new RuntimeException('Unexpected fake probe request.');
    });
}

test('simulation prepares five categories and isolation variant without any HTTP', function () {
    $data = f21PrepareLegacyFull();
    expect($data['state'])->toBe('prepared')->and($data['requests'])->toBe(0)
        ->and($data['fixtures'])->toHaveCount(6)->and($data['plan'])->toHaveCount(12)
        ->and($data['availability'])->toBe('not_verified_no_api_calls');
    Http::assertNothingSent();
    foreach ((new ProbeFixtures)->all() as $name => $sample) {
        expect(hash_file('sha256', $this->probeRoot.'/'.$data['id'].'/'.$name.'.pdf'))->toBe(hash('sha256', $sample['bytes']));
    }
});

test('CLI is offline by default and refuses unauthorized real cleanup or execution', function () {
    expect(Artisan::call('gemini:file-search-probe'))->toBe(0);
    $data = f21PrepareLegacyFull();
    expect(Artisan::call('gemini:file-search-probe', ['--real' => true, '--run' => $data['id'], '--authorize' => $data['id']]))->toBe(1);
    config(['gemini.allow_real' => true]);
    expect(Artisan::call('gemini:file-search-probe', ['--real' => true, '--run' => $data['id'], '--authorize' => 'wrong']))->toBe(1)
        ->and(Artisan::call('gemini:file-search-probe', ['--cleanup' => true, '--run' => $data['id']]))->toBe(1);
    Http::assertNothingSent();
});

test('the client blocks direct calls before authorization even with a configured key', function () {
    expect(fn () => app(GeminiClient::class)->request('GET', '/v1beta/models'))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

test('all synthetic PDFs pass the unchanged isolated inspector and the scan has no local text', function () {
    $data = f21PrepareLegacyFull();
    foreach ((new ProbeFixtures)->all() as $name => $sample) {
        $result = app(PdfProbe::class)->inspect($this->probeRoot.'/'.$data['id'].'/'.$name.'.pdf');
        expect($result['structure'])->toBe('valid_by_local_parser')
            ->and($result['pages'])->toBe($name === 'last-page' ? 3 : 1)
            ->and($result['sha256'])->toBe(hash('sha256', $sample['bytes']))
            ->and($result['text_diagnostic'])->toBe($name === 'scan' ? 'not_recovered' : 'recovered');
    }
});

test('a fully faked real lifecycle indexes polls queries verifies and cleans only owned stores', function () {
    $data = f21PrepareLegacyFull();
    config(['gemini.allow_real' => true]);
    f21Provider();
    $result = app(FileSearchProbe::class)->execute($data['id'], true, $data['id']);
    expect($result['state'])->toBe('cleaned')->and($result['results'])->toHaveCount(12)
        ->and($result['generations'])->toBe(12)->and($result['reserved_usd'])->toBeLessThan(3)
        ->and($result['stores']['A']['deleted'])->toBeTrue()->and($result['stores']['B']['deleted'])->toBeTrue();
    foreach ($result['results'] as $row) {
        expect($row['evaluation']['answer_matches'])->toBeTrue()->and($row['evaluation']['unknown_reference'])->toBeFalse();
    }
    expect(file_get_contents($this->probeRoot.'/'.$data['id'].'/manifest.json'))->not->toContain('synthetic-test-key', 'upload_id=');
    $again = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true);
    expect($again['requests'])->toBe($result['requests']);
});

test('ambiguous mutations are journaled and never resent on resume', function () {
    $data = f21PrepareLegacyFull();
    config(['gemini.allow_real' => true]);
    f21Provider(fn (Request $r) => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/fileSearchStores'
        ? throw new RuntimeException('secret transport internals') : null);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class, 'Probe paused');
    $paused = f21Read($this->probeRoot, $data['id']);
    expect($paused['inflight']['label'])->toBe('create-A')->and($paused['state'])->toBe('paused');
    $count = count(Http::recorded());
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    expect(count(Http::recorded()))->toBe($count);
    expect(file_get_contents($this->probeRoot.'/'.$data['id'].'/manifest.json'))->not->toContain('secret transport internals');
});

test('a bounded indexing wait can resume without reuploading confirmed bytes', function () {
    $data = f21PrepareLegacyFull();
    config(['gemini.allow_real' => true, 'gemini.poll_attempts' => 1]);
    f21Provider(fn (Request $r) => str_contains($r->url(), '/operations/') ? Http::response(['name' => substr(parse_url($r->url(), PHP_URL_PATH), 9), 'done' => false]) : null);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $paused = f21Read($this->probeRoot, $data['id']);
    expect($paused['uploads']['text']['active'])->toBeFalse()->and($paused['inflight'])->toBeNull();
    Http::assertSentCount(6);
});

test('wrong scope operation and untrusted session redirects are rejected', function (string $case) {
    $data = f21PrepareLegacyFull();
    config(['gemini.allow_real' => true]);
    f21Provider(function (Request $r) use ($case) {
        if (str_contains($r->url(), '/upload/') && $r->hasHeader('X-Goog-Upload-Protocol')) {
            return Http::response('', 200, ['x-goog-upload-url' => $case === 'host'
                ? 'https://attacker.invalid/upload/v1beta/fileSearchStores/probe-a:uploadToFileSearchStore?upload_id=text'
                : 'https://generativelanguage.googleapis.com/upload/v1beta/fileSearchStores/probe-a:uploadToFileSearchStore?upload_id=text']);
        }
        if ($case === 'scope' && str_contains($r->url(), 'upload_id=')) {
            return Http::response(['name' => 'fileSearchStores/other/operations/unknown', 'done' => true]);
        }

        return null;
    });
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'attacker.invalid') || str_contains($r->url(), '/v1/interactions'));
})->with(['host', 'scope']);

test('resource and budget limits stop before paid requests', function (string $limit, mixed $value) {
    $data = f21PrepareLegacyFull();
    config(['gemini.allow_real' => true, 'gemini.'.$limit => $value]);
    f21Provider();
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/v1/interactions'));
})->with([['budget_usd', 0.01], ['max_requests', 1], ['max_generations', 0]]);

test('cleanup rejects unknown resources or changed ownership without sending DELETE', function (bool $changedOwner) {
    $data = f21PrepareLegacyFull();
    $data['mode'] = 'real';
    $data['stores'] = ['A' => ['name' => $changedOwner ? 'fileSearchStores/probe-a' : 'fileSearchStores/../other',
        'display_name' => 'f21-'.$data['id'].'-A', 'deleted' => false]];
    f21Save($this->probeRoot, $data);
    config(['gemini.allow_real' => true]);
    Http::fake(['*' => Http::response(['name' => 'fileSearchStores/probe-a', 'displayName' => 'someone-else'])]);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
})->with([true, false]);

test('cleanup resumes after DELETE acknowledgment was lost using GET absence', function () {
    $data = f21PrepareLegacyFull();
    $data['mode'] = 'real';
    $data['stores'] = ['A' => ['name' => 'fileSearchStores/probe-a', 'display_name' => 'f21-'.$data['id'].'-A', 'deleted' => false]];
    $data['inflight'] = ['label' => 'cleanup-delete'];
    f21Save($this->probeRoot, $data);
    config(['gemini.allow_real' => true]);
    Http::fake(['*' => Http::response([], 404)]);
    $result = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true);
    expect($result['state'])->toBe('cleaned');
    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
});

test('journal lock excludes another owner and UUID paths cannot escape the private root', function () {
    $journal = new ProbeJournal;
    $journal->open();
    try {
        expect(fn () => (new ProbeJournal)->open($journal->data['id']))->toThrow(RuntimeException::class, 'busy');
        expect(fn () => (new ProbeJournal)->open('../escape'))->toThrow(RuntimeException::class);
    } finally {
        $journal->close();
    }
});

test('journal removes credentials even when an upstream response echoes them', function () {
    $journal = new ProbeJournal;
    $journal->open();
    $journal->data['echo'] = 'synthetic-test-key';
    $journal->save();
    expect(file_get_contents($this->probeRoot.'/'.$journal->data['id'].'/manifest.json'))->not->toContain('synthetic-test-key');
    $journal->close();
});

test('evidence preserves missing pages and distinguishes unknown or missing source references', function () {
    $evidence = new ProbeEvidence;
    $response = ['status' => 'completed', 'steps' => [['type' => 'model_output',
        'content' => [['type' => 'text', 'text' => '731', 'annotations' => [['type' => 'file_citation', 'file_name' => 'doc-a']]]]]]];
    $result = $evidence->evaluate($response, ['doc-a' => 'text'], '731', 'text', 1, false);
    expect($result['citations'][0]['provider_page'])->toBeNull()->and($result['citations'][0]['provider_source'])->toBeNull()
        ->and($result['estimated_generation_usd'])->toBeNull()->and($result['scientific_verification'])->toBe('not_performed');
    $result = $evidence->evaluate($response, [], '731', 'text', 1, false);
    expect($result['unknown_reference'])->toBeTrue()->and($result['evidence_available'])->toBeFalse();
});

test('invalid JSON and incomplete generations cannot be treated as validated answers', function () {
    $response = ['status' => 'incomplete', 'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => '{invalid']]]]];
    $result = (new ProbeEvidence)->evaluate($response, [], '731', 'text', 1, true);
    expect($result['json_valid'])->toBeFalse()->and($result['response_status'])->toBe('incomplete')
        ->and($result['answer_matches'])->toBeFalse();
});

test('client sanitizes server errors and refuses off-host paths or unexpected API routes', function () {
    config(['gemini.allow_real' => true]);
    $client = app(GeminiClient::class);
    $id = (string) Str::uuid();
    $client->authorize($id, $id);
    Http::fake(['*' => Http::response('synthetic-test-key private provider details', 429)]);
    expect(fn () => $client->request('GET', '/v1beta/models'))->toThrow(RuntimeException::class, 'Gemini HTTP 429; no automatic retry');
    expect(fn () => $client->request('GET', 'https://attacker.invalid'))->toThrow(RuntimeException::class, 'endpoint');
    expect(fn () => $client->request('GET', '/v1beta/files'))->toThrow(RuntimeException::class, 'endpoint');
    Http::assertSentCount(1);
});

test('unknown creation intent survives cleanup of known resources and blocks a false clean result', function () {
    $data = f21PrepareLegacyFull();
    $data['mode'] = 'real';
    $data['inflight'] = ['label' => 'create-B', 'outcome' => 'unconfirmed'];
    $data['stores'] = ['A' => ['name' => 'fileSearchStores/probe-a', 'display_name' => 'f21-'.$data['id'].'-A', 'deleted' => false]];
    f21Save($this->probeRoot, $data);
    config(['gemini.allow_real' => true]);
    Http::fake(['*' => Http::response([], 404)]);
    $result = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true);
    expect($result['state'])->toBe('cleanup_incomplete_unknown_resource')
        ->and($result['unresolved_intents'][0]['label'])->toBe('create-B');
    $count = count(Http::recorded());
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    expect(count(Http::recorded()))->toBe($count);
});

test('incomplete response or missing usage remains paused on resume', function (string $case) {
    $data = f21PrepareLegacyFull();
    config(['gemini.allow_real' => true]);
    f21Provider(fn (Request $request) => str_ends_with($request->url(), '/v1/interactions') ? Http::response([
        'status' => $case === 'incomplete' ? 'incomplete' : 'completed',
        'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => '731']]]],
    ]) : null);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $paused = f21Read($this->probeRoot, $data['id']);
    expect($paused['results'])->toHaveCount(1)->and($paused['inflight'])->toBeNull();
    $count = count(Http::recorded());
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    expect(count(Http::recorded()))->toBe($count);
})->with(['incomplete', 'missing-usage']);

test('failed indexing or inactive documents never trigger generation', function (string $case) {
    $data = f21PrepareLegacyFull();
    config(['gemini.allow_real' => true]);
    f21Provider(function (Request $request) use ($case) {
        if ($case === 'failed-operation' && str_contains($request->url(), '/operations/')) {
            return Http::response(['name' => substr(parse_url($request->url(), PHP_URL_PATH), 9),
                'done' => true, 'error' => ['code' => 3, 'message' => 'synthetic failure']]);
        }
        if ($case === 'inactive' && str_contains($request->url(), '/documents/')) {
            return Http::response(['name' => substr(parse_url($request->url(), PHP_URL_PATH), 9), 'state' => 'STATE_PENDING']);
        }

        return null;
    });
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/v1/interactions'));
})->with(['failed-operation', 'inactive']);

test('a lost cleanup response is recoverable without resending a confirmed delete', function () {
    $data = f21PrepareLegacyFull();
    $data['mode'] = 'real';
    $data['stores'] = ['A' => ['name' => 'fileSearchStores/probe-a', 'display_name' => 'f21-'.$data['id'].'-A', 'deleted' => false]];
    f21Save($this->probeRoot, $data);
    config(['gemini.allow_real' => true]);
    $deleted = false;
    Http::fake(function (Request $r) use (&$deleted, $data) {
        if ($r->method() === 'DELETE') {
            $deleted = true;
            throw new RuntimeException('lost acknowledgement');
        }

        if (str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/documents')) {
            return Http::response(['documents' => []]);
        }

        return $deleted ? Http::response([], 404) : Http::response(['name' => 'fileSearchStores/probe-a', 'displayName' => 'f21-'.$data['id'].'-A']);
    });
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    expect(f21Read($this->probeRoot, $data['id'])['inflight']['label'])->toBe('cleanup-delete');
    $result = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true);
    expect($result['state'])->toBe('cleaned');
    // The failed DELETE is intentionally not a confirmed request in Laravel's recording.
    expect($deleted)->toBeTrue();
});

test('malformed responses and oversized bodies are rejected without leaking server content', function (string $case) {
    config(['gemini.allow_real' => true]);
    $client = app(GeminiClient::class);
    $id = (string) Str::uuid();
    $client->authorize($id, $id);
    Http::fake(['*' => Http::response($case === 'size' ? str_repeat('X', 2 * 1024 * 1024 + 1) : '<html>not JSON</html>')]);
    expect(fn () => $client->json($client->request('GET', '/v1beta/models')))->toThrow(RuntimeException::class);
})->with(['size', 'invalid-json']);

test('simulation cannot replace a real manifest and changed fixture bytes cannot be uploaded', function () {
    $data = f21PrepareLegacyFull();
    $data['mode'] = 'real';
    f21Save($this->probeRoot, $data);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id']))->toThrow(RuntimeException::class);
    file_put_contents($this->probeRoot.'/'.$data['id'].'/text.pdf', 'tampered');
    config(['gemini.allow_real' => true]);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

test('default stray-request guard blocks an unfaked Gemini request', function () {
    config(['gemini.allow_real' => true]);
    $client = app(GeminiClient::class);
    $id = (string) Str::uuid();
    $client->authorize($id, $id);
    expect(fn () => $client->request('GET', '/v1beta/models'))->toThrow(RuntimeException::class, 'transport failed');
    Http::assertNothingSent();
});

test('observed consumption stops further generation when it exceeds reservations', function () {
    $data = f21PrepareLegacyFull();
    config(['gemini.allow_real' => true]);
    f21Provider(fn (Request $r) => str_ends_with($r->url(), '/v1/interactions') ? Http::response([
        'status' => 'completed', 'model' => 'gemini-4-hydrogen',
        'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => '731']]]],
        'usage' => ['total_input_tokens' => 2000000, 'total_output_tokens' => 0, 'total_thought_tokens' => 0, 'total_tool_use_tokens' => 0],
    ]) : null);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    expect(f21Read($this->probeRoot, $data['id'])['generations'])->toBe(1);
});

test('model changes unknown candidates expired prices and missing runs are refused before HTTP', function (string $case) {
    $data = f21PrepareLegacyFull();
    config(['gemini.allow_real' => true]);
    $model = null;
    if ($case === 'expired') {
        config(['gemini.pricing_valid_through' => '2000-01-01']);
    } elseif ($case === 'unknown') {
        $model = 'unapproved-model';
    } elseif ($case === 'changed') {
        $data['model'] = 'gemini-3.8-flash';
        f21Save($this->probeRoot, $data);
    } else {
        $data['id'] = (string) Str::uuid();
    }
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], model: $model))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
})->with(['expired', 'unknown', 'changed', 'missing-run']);

test('pricing distinguishes candidates and includes separately reported thinking tokens', function () {
    foreach (['gemini-4-hydrogen' => 16.5, 'gemini-3.8-flash' => 8.25] as $model => $expected) {
        $result = (new ProbeEvidence)->evaluate(['model' => $model, 'usage' => [
            'total_input_tokens' => 1000000, 'total_output_tokens' => 1000000, 'total_thought_tokens' => 1000000, 'total_tool_use_tokens' => 0,
        ]], [], '', null, null, false);
        expect($result['estimated_generation_usd'])->toBe($expected);
    }
});

test('completion in the last allowed poll is accepted without increasing the poll budget', function () {
    $data = f21PrepareLegacyFull();
    config(['gemini.allow_real' => true, 'gemini.poll_attempts' => 1]);
    f21Provider();
    $result = app(FileSearchProbe::class)->execute($data['id'], true, $data['id']);
    expect($result['state'])->toBe('cleaned')->and($result['results'])->toHaveCount(12);
    expect(Http::recorded(fn (Request $r) => str_contains($r->url(), '/operations/')))->toHaveCount(6);
});

test('synthetic text table encoding and final-page ground truth are present in the original bytes', function () {
    $fixtures = (new ProbeFixtures)->all();
    foreach (['text' => '731', 'table' => 'South', 'encoding' => 'CAFÉ-946', 'last-page' => '418'] as $name => $needle) {
        $document = (new Parser)->parseContent($fixtures[$name]['bytes']);
        expect($document->getText())->toContain($needle);
    }
    $document = (new Parser)->parseContent($fixtures['last-page']['bytes']);
    expect($document->getPages()[0]->getText())->not->toContain('418')
        ->and($document->getPages()[1]->getText())->not->toContain('418')
        ->and($document->getPages()[2]->getText())->toContain('418');
});

/** @param array<string,string> $documents fixture => remote document ID */
function f21CleanupManifest(array $documents = []): array
{
    $data = f21PrepareLegacyFull();
    $data['mode'] = 'real';
    $data['stores'] = ['A' => ['name' => 'fileSearchStores/probe-a', 'display_name' => 'f21-'.$data['id'].'-A', 'deleted' => false]];
    foreach ($documents as $fixture => $id) {
        $data['uploads'][$fixture] = ['document' => 'fileSearchStores/probe-a/documents/'.$id, 'active' => true];
    }
    f21Save((string) config('gemini.root'), $data);
    config(['gemini.allow_real' => true]);

    return $data;
}

/** Fake immutable identities and provider nonempty-store precondition. */
function f21CleanupProvider(array $data, array $names = [], ?Closure $intercept = null): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    $documents = array_fill_keys($names, true);
    $deleted = false;
    Http::fake(function (Request $request) use ($data, &$documents, &$deleted, $intercept) {
        if ($intercept !== null && ($response = $intercept($request)) !== null) {
            return $response;
        }
        $path = parse_url($request->url(), PHP_URL_PATH);
        $store = 'fileSearchStores/probe-a';
        if ($path === '/v1beta/'.$store.'/documents') {
            return Http::response(['documents' => array_map(fn ($id) => ['name' => $store.'/documents/'.$id], array_keys($documents))]);
        }
        if (str_starts_with($path, '/v1beta/'.$store.'/documents/')) {
            $id = basename($path);
            if ($request->method() === 'DELETE') {
                $known = array_map(fn ($upload) => $upload['document'] ?? $upload['operation']['response']['documentName'] ?? null, $data['uploads']);
                expect($store.'/documents/'.$id)->toBeIn($known)
                    ->and($request['force'])->toBe('true');
                unset($documents[$id]);

                return Http::response('{}');
            }

            return isset($documents[$id]) ? Http::response(['name' => $store.'/documents/'.$id]) : Http::response([], 404);
        }
        if ($path === '/v1beta/'.$store) {
            if ($request->method() === 'DELETE') {
                expect($request['force'])->toBe('false')->and($documents)->toBeEmpty();
                $deleted = true;

                return Http::response('{}');
            }

            return $deleted ? Http::response([], 404) : Http::response([
                'name' => $store, 'displayName' => $data['stores']['A']['display_name'],
            ]);
        }
        throw new RuntimeException('Unrecognized simulated cleanup endpoint.');
    });
}

test('an empty store is inventoried twice and deleted only with explicit force=false', function (string $empty) {
    $data = f21CleanupManifest();
    f21CleanupProvider($data, intercept: fn (Request $r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/documents')
        ? Http::response($empty) : null);
    $result = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true);
    expect($result['state'])->toBe('cleaned')->and($result['cleanup_inventory']['A']['complete'])->toBeTrue();
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r['force'] === 'false');
    Http::assertSentCount(6);
})->with(['{}', '{"documents":[]}']);

test('owned documents and their chunks are removed individually before the empty store', function () {
    $data = f21CleanupManifest(['text' => 'one', 'table' => 'two']);
    f21CleanupProvider($data, ['one', 'two']);
    $result = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true);
    expect($result['state'])->toBe('cleaned')->and($result['cleanup_documents'])->toHaveCount(2);
    $deletes = Http::recorded(fn (Request $r) => $r->method() === 'DELETE')->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_PATH))->values()->all();
    expect($deletes)->toBe(['/v1beta/fileSearchStores/probe-a/documents/one', '/v1beta/fileSearchStores/probe-a/documents/two', '/v1beta/fileSearchStores/probe-a']);
});

test('an unknown document mixed with owned documents prevents every destructive request', function () {
    $data = f21CleanupManifest(['text' => 'owned']);
    f21CleanupProvider($data, ['owned', 'foreign']);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    $result = f21Read($this->probeRoot, $data['id']);
    expect($result['stores']['A']['deleted'])->toBeFalse()
        ->and($result['incidents'][0]['detail'])->toContain('Unknown document');
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
});

test('all inventory pages are read with a stable pageSize before any document deletion', function (bool $unknown) {
    $data = f21CleanupManifest(['text' => 'one', 'table' => 'two']);
    $pages = 0;
    $deletedDocument = false;
    f21CleanupProvider($data, ['one', 'two'], function (Request $r) use (&$pages, &$deletedDocument, $unknown) {
        if ($r->method() === 'DELETE') {
            $deletedDocument = true;
            expect($pages)->toBe(2);
        }
        if (! $deletedDocument && str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/documents')) {
            $pages++;
            expect((int) $r['pageSize'])->toBe(20);
            if ($pages === 1) {
                expect($r['pageToken'] ?? null)->toBeNull();

                return Http::response(['documents' => [['name' => 'fileSearchStores/probe-a/documents/one']], 'nextPageToken' => 'opaque+/=token']);
            }
            expect($r['pageToken'])->toBe('opaque+/=token');

            return Http::response(['documents' => [['name' => 'fileSearchStores/probe-a/documents/'.($unknown ? 'foreign' : 'two')]]]);
        }

        return null;
    });
    if ($unknown) {
        expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
    } else {
        expect(app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true)['state'])->toBe('cleaned');
    }
    expect($pages)->toBe(2);
})->with([true, false]);

test('malformed incomplete repeated or foreign inventories preserve the store', function (string $case) {
    $data = f21CleanupManifest(['text' => 'one']);
    $page = 0;
    f21CleanupProvider($data, ['one'], function (Request $r) use ($case, &$page) {
        if (! str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/documents')) {
            return null;
        }
        $page++;

        return match ($case) {
            'http' => Http::response([], 503),
            'network' => throw new RuntimeException('synthetic disconnected inventory'),
            'html' => Http::response('<html>error</html>'),
            'array-root' => Http::response('[]'),
            'wrong-object' => Http::response(['name' => 'unexpected']),
            'null-items' => Http::response(['documents' => null]),
            'not-list' => Http::response(['documents' => ['key' => ['name' => 'fileSearchStores/probe-a/documents/one']]]),
            'foreign-scope' => Http::response(['documents' => [['name' => 'fileSearchStores/other/documents/one']]]),
            'duplicate-id' => Http::response(['documents' => [['name' => 'fileSearchStores/probe-a/documents/one'], ['name' => 'fileSearchStores/probe-a/documents/one']]]),
            'duplicate-pages' => Http::response(['documents' => [['name' => 'fileSearchStores/probe-a/documents/one']], 'nextPageToken' => 'page-'.$page]),
            'repeated-token' => Http::response(['documents' => [], 'nextPageToken' => 'repeat']),
            'null-token' => Http::response(['documents' => [], 'nextPageToken' => null]),
            'non-string-token' => Http::response(['documents' => [], 'nextPageToken' => 123]),
            'page-limit' => Http::response(['documents' => [], 'nextPageToken' => 'page-'.$page]),
            'late-error' => $page === 1 ? Http::response(['documents' => [['name' => 'fileSearchStores/probe-a/documents/one']], 'nextPageToken' => 'next']) : Http::response([], 500),
        };
    });
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    $result = f21Read($this->probeRoot, $data['id']);
    expect($result['stores']['A']['deleted'])->toBeFalse()
        ->and($result['cleanup_inventory']['A']['complete'])->toBeFalse();
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
})->with(['http', 'network', 'html', 'array-root', 'wrong-object', 'null-items', 'not-list', 'foreign-scope', 'duplicate-id', 'duplicate-pages', 'repeated-token', 'null-token', 'non-string-token', 'page-limit', 'late-error']);

test('a missing registered document is verified absent without resending DELETE', function () {
    $data = f21CleanupManifest(['text' => 'already-absent']);
    f21CleanupProvider($data);
    $result = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true);
    expect($result['cleanup_documents']['fileSearchStores/probe-a/documents/already-absent']['state'])->toBe('deleted')
        ->and($result['state'])->toBe('cleaned');
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/documents/'));
});

test('a registered document omitted from inventory but still readable blocks all deletion', function () {
    $data = f21CleanupManifest(['text' => 'one']);
    f21CleanupProvider($data, ['one'], fn (Request $r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/documents')
        ? Http::response('{}') : null);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
});

test('an uncertain document DELETE preserves the store and retries only after a fresh explicit cleanup', function (bool $serverDeleted) {
    $data = f21CleanupManifest(['text' => 'one']);
    $attempts = 0;
    $absent = false;
    f21CleanupProvider($data, ['one'], function (Request $r) use (&$attempts, &$absent, $serverDeleted) {
        $path = parse_url($r->url(), PHP_URL_PATH);
        if ($r->method() === 'DELETE' && str_contains($path, '/documents/')) {
            $attempts++;
            $absent = $serverDeleted || $attempts > 1;
            if ($attempts === 1) {
                throw new RuntimeException('synthetic lost document acknowledgment');
            }

            return Http::response('{}');
        }
        if ($absent && str_ends_with($path, '/documents')) {
            return Http::response('{}');
        }
        if ($absent && str_contains($path, '/documents/')) {
            return Http::response([], 404);
        }
        if ($absent && $r->method() === 'DELETE') {
            expect($r['force'])->toBe('false');

            return Http::response('{}');
        }

        return null;
    });
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    $paused = f21Read($this->probeRoot, $data['id']);
    expect($paused['stores']['A']['deleted'])->toBeFalse()
        ->and($paused['inflight']['resource'])->toBe('fileSearchStores/probe-a/documents/one');
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' && ! str_contains($r->url(), '/documents/'));
    // The subsequent invocation has a new fake backend reflecting confirmed remote absence.
    if ($serverDeleted) {
        f21CleanupProvider($data);
        $result = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true);
        expect($result['state'])->toBe('cleaned');
        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/documents/'));
    } else {
        f21CleanupProvider($data, ['one']);
        expect(app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true)['state'])->toBe('cleaned');
    }
})->with([true, false]);

test('a successful DELETE without confirmed absence does not authorize store deletion', function () {
    $data = f21CleanupManifest(['text' => 'one']);
    f21CleanupProvider($data, ['one'], fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/documents/')
        ? Http::response('{}') : null);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    expect(f21Read($this->probeRoot, $data['id'])['inflight']['resource'])->toBe('fileSearchStores/probe-a/documents/one');
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' && ! str_contains($r->url(), '/documents/'));
});

test('unknown arrivals during cleanup preserve the store even after owned documents were deleted', function (bool $afterFinalInventory) {
    $data = f21CleanupManifest(['text' => 'one']);
    $inventories = 0;
    f21CleanupProvider($data, ['one'], function (Request $r) use (&$inventories, $afterFinalInventory) {
        $path = parse_url($r->url(), PHP_URL_PATH);
        if (str_ends_with($path, '/documents')) {
            $inventories++;
            if (! $afterFinalInventory && $inventories === 2) {
                return Http::response(['documents' => [['name' => 'fileSearchStores/probe-a/documents/foreign']]]);
            }
        }
        if ($afterFinalInventory && $r->method() === 'DELETE' && ! str_contains($path, '/documents/')) {
            expect($r['force'])->toBe('false');

            return Http::response([], 409); // A concurrent insertion wins; the provider refuses the nonempty store.
        }

        return null;
    });
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    $paused = f21Read($this->probeRoot, $data['id']);
    expect($paused['cleanup_documents']['fileSearchStores/probe-a/documents/one']['state'])->toBe('deleted')
        ->and($paused['stores']['A']['deleted'])->toBeFalse();
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/documents/foreign'));
})->with([true, false]);

test('pending or uncertain uploads preserve a present store without deleting anything', function (bool $unknown) {
    $data = f21CleanupManifest();
    if ($unknown) {
        $data['inflight'] = ['label' => 'upload-finish-text'];
    } else {
        $data['uploads']['text'] = ['operation' => ['name' => 'fileSearchStores/probe-a/operations/pending', 'done' => false]];
    }
    f21Save($this->probeRoot, $data);
    f21CleanupProvider($data, intercept: fn (Request $r) => str_contains($r->url(), '/operations/')
        ? Http::response(['name' => 'fileSearchStores/probe-a/operations/pending', 'done' => false]) : null);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
})->with([true, false]);

test('confirmed upload operation identity can be cleaned before its ACTIVE verification', function () {
    $data = f21CleanupManifest();
    $data['uploads']['text'] = ['operation' => ['name' => 'fileSearchStores/probe-a/operations/upload', 'done' => true,
        'response' => ['documentName' => 'fileSearchStores/probe-a/documents/one']]];
    f21Save($this->probeRoot, $data);
    f21CleanupProvider($data, ['one']);
    expect(app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true)['state'])->toBe('cleaned');
});
test('the client rejects forced store deletion before sending HTTP', function () {
    config(['gemini.allow_real' => true]);
    $client = app(GeminiClient::class);
    $id = (string) Str::uuid();
    $client->authorize($id, $id);
    expect(fn () => $client->request('DELETE', '/v1beta/fileSearchStores/probe-a', ['force' => true]))->toThrow(RuntimeException::class, 'force=false');
    expect(fn () => $client->request('DELETE', '/v1beta/fileSearchStores/probe-a'))->toThrow(RuntimeException::class, 'force=false');
    Http::assertNothingSent();
});

test('an error confirming a document deletion preserves its intent until a later GET proves absence', function () {
    $data = f21CleanupManifest(['text' => 'one']);
    f21CleanupProvider($data, ['one'], fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), '/documents/one')
        ? Http::response([], 500) : null);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    expect(f21Read($this->probeRoot, $data['id'])['inflight']['resource'])->toBe('fileSearchStores/probe-a/documents/one');
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' && ! str_contains($r->url(), '/documents/'));
    f21CleanupProvider($data);
    expect(app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true)['state'])->toBe('cleaned');
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/documents/'));
});

test('an unconfirmed store DELETE remains pending instead of reporting success', function () {
    $data = f21CleanupManifest();
    f21CleanupProvider($data, intercept: fn (Request $r) => $r->method() === 'DELETE' ? Http::response('{}') : null);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    $paused = f21Read($this->probeRoot, $data['id']);
    expect($paused['stores']['A']['deleted'])->toBeFalse()
        ->and($paused['inflight']['resource'])->toBe('fileSearchStores/probe-a');
});

test('the per-attempt cleanup limit permits explicit recovery without resetting historical counters', function () {
    $data = f21CleanupManifest();
    $data['cleanup_requests'] = 30;
    f21Save($this->probeRoot, $data);
    f21CleanupProvider($data);
    $result = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true);
    expect($result['state'])->toBe('cleaned')->and($result['cleanup_requests'])->toBe(36);
});

test('invalid or conflicting manifest document identities never authorize remote deletion', function (string $case) {
    $data = f21CleanupManifest(['text' => 'one']);
    if ($case === 'scope') {
        $data['uploads']['text']['document'] = 'fileSearchStores/other/documents/one';
    } elseif ($case === 'duplicate') {
        $data['uploads']['table'] = $data['uploads']['text'];
    } else {
        $data['uploads']['text']['operation'] = ['name' => 'fileSearchStores/probe-a/operations/upload', 'done' => true,
            'response' => ['documentName' => 'fileSearchStores/probe-a/documents/different']];
    }
    f21Save($this->probeRoot, $data);
    f21CleanupProvider($data, ['one']);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
})->with(['scope', 'duplicate', 'conflict']);

test('completed cleanup is idempotent and does not resubmit any provider request', function () {
    $data = f21CleanupManifest(['text' => 'one']);
    f21CleanupProvider($data, ['one']);
    $first = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true);
    $count = count(Http::recorded());
    $second = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true);
    expect($second['state'])->toBe('cleaned')->and($second['requests'])->toBe($first['requests'])
        ->and(count(Http::recorded()))->toBe($count);
});

test('smoke CLI prepares only the last page fixture and three questions offline', function () {
    expect(Artisan::call('gemini:file-search-probe', ['--profile' => 'smoke']))->toBe(0);
    expect(Artisan::output())->toContain('Profile: smoke', 'Requests: 0; generations: 0');
    $paths = File::glob($this->probeRoot.'/*/manifest.json');
    $data = json_decode(file_get_contents($paths[0]), true, flags: JSON_THROW_ON_ERROR);
    expect($data['profile'])->toBe('smoke')->and(array_keys($data['fixtures']))->toBe(['last-page'])
        ->and(array_column($data['plan'], 'id'))->toBe(['last-page', 'absent', 'json-last-page'])
        ->and(File::glob(dirname($paths[0]).'/*.pdf'))->toHaveCount(1);
    $again = app(FileSearchProbe::class)->execute($data['id']);
    expect($again['profile'])->toBe('smoke')->and($again['plan'])->toBe($data['plan'])
        ->and($again['fixtures'])->toBe($data['fixtures']);
    Http::assertNothingSent();
});

test('smoke profile cannot be changed and changed plans or metadata are rejected before HTTP', function (string $change) {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    if ($change === 'plan') {
        $data['plan'][0]['question'] = 'Changed question';
    } elseif ($change === 'metadata') {
        $data['fixtures']['last-page']['sha256'] = str_repeat('0', 64);
    }
    f21Save($this->probeRoot, $data);
    config(['gemini.allow_real' => true]);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], profile: $change === 'profile' ? 'full' : null))
        ->toThrow(RuntimeException::class);
    Http::assertNothingSent();
})->with(['profile', 'plan', 'metadata']);

test('full profile and legacy full manifests remain independent of smoke', function () {
    $data = f21PrepareLegacyFull();
    expect($data['profile'])->toBe('full')->and($data['plan'])->toHaveCount(12)->and($data['fixtures'])->toHaveCount(6);
    unset($data['profile']);
    f21Save($this->probeRoot, $data);
    $again = app(FileSearchProbe::class)->execute($data['id']);
    expect($again['profile'])->toBe('full')->and($again['plan'])->toBe($data['plan']);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], profile: 'smoke'))->toThrow(RuntimeException::class);
    expect(fn () => app(FileSearchProbe::class)->execute(profile: 'unknown'))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

test('smoke fake execution records three results and cleans only its own single store and PDF', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true]);
    f21Provider(profile: 'smoke');
    $result = app(FileSearchProbe::class)->execute($data['id'], true, $data['id']);
    expect($result['state'])->toBe('cleaned')->and($result['generations'])->toBe(3)
        ->and(array_keys($result['stores']))->toBe(['A'])->and(array_keys($result['uploads']))->toBe(['last-page'])
        ->and($result['summary']['answers_matching'])->toBe(3)->and($result['reserved_usd'])->toBeLessThan(0.63)
        ->and($result['results']['last-page']['evaluation']['citations'][0]['provider_page'])->toBe(3)
        ->and($result['results']['json-last-page']['evaluation']['json_valid'])->toBeTrue()
        ->and($result['stores']['A']['deleted'])->toBeTrue();
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'probe-b'));
    $count = count(Http::recorded());
    expect(app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true)['state'])->toBe('cleaned');
    expect(count(Http::recorded()))->toBe($count);
});

test('smoke generation cap is three even if the configured ceiling is higher', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    $data['generations'] = 3;
    f21Save($this->probeRoot, $data);
    config(['gemini.allow_real' => true, 'gemini.max_generations' => 100]);
    f21Provider(profile: 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    expect(f21Read($this->probeRoot, $data['id'])['generations'])->toBe(3);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/v1/interactions'));
});

test('smoke keeps request budget and configured lower generation ceilings', function (string $limit, mixed $value) {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true, 'gemini.'.$limit => $value]);
    f21Provider(profile: 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/v1/interactions'));
})->with([['budget_usd', 0.01], ['max_requests', 1], ['max_generations', 0]]);

test('smoke indexing resumes without publishing or uploading the PDF again', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true, 'gemini.poll_attempts' => 1]);
    $pending = true;
    f21Provider(function (Request $r) use (&$pending) {
        if ($pending && str_contains($r->url(), '/operations/')) {
            return Http::response(['name' => substr(parse_url($r->url(), PHP_URL_PATH), 9), 'done' => false]);
        }

        return null;
    }, 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $pending = false;
    $result = app(FileSearchProbe::class)->execute($data['id'], true, $data['id']);
    expect($result['state'])->toBe('cleaned')->and($result['profile'])->toBe('smoke')->and($result['generations'])->toBe(3);
    expect(Http::recorded(fn (Request $r) => str_starts_with(parse_url($r->url(), PHP_URL_PATH), '/upload/')))->toHaveCount(2);
});

test('smoke uncertain generation is never resent and cleanup preserves unconfirmed resources', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true]);
    f21Provider(fn (Request $r) => str_contains($r->url(), '/v1/interactions') ? throw new RuntimeException('simulated disconnect') : null, 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $count = count(Http::recorded());
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    expect(count(Http::recorded()))->toBe($count);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    $result = f21Read($this->probeRoot, $data['id']);
    expect($result['state'])->toBe('paused')->and($result['generations'])->toBe(1)
        ->and($result['unresolved_intents'][0]['label'])->toBe('query-last-page');
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
});

test('smoke cannot execute real requests without the existing explicit authorization gates', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    config(['gemini.allow_real' => true]);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, 'wrong'))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

function f21ObservedResponse(): array
{
    return ['status' => 'completed', 'model' => 'gemini-4-hydrogen',
        'usage' => ['total_input_tokens' => 472, 'total_output_tokens' => 39, 'total_thought_tokens' => 79, 'total_tool_use_tokens' => 613, 'total_tokens' => 1203],
        'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => '418',
            'annotations' => [['type' => 'file_citation', 'file_name' => 'last-page', 'document_uri' => 'fileSearchStores/probe-a',
                'source' => 'Introduction: no final value here. Methods: no final value here. Final result: the LANTERN value is 418.',
                'custom_metadata' => ['probe_document' => 'last-page', 'sha256' => hash('sha256', (new ProbeFixtures)->all()['last-page']['bytes'])],
                'page_number' => 1]]]]]]];
}

function f21EvidenceDocuments(): array
{
    return ['fileSearchStores/probe-a/documents/last-page' => ['local' => 'last-page', 'store' => 'fileSearchStores/probe-a',
        'sha256' => hash('sha256', (new ProbeFixtures)->all()['last-page']['bytes'])]];
}

test('observed Interactions citation identifies a document without rewriting its incorrect page', function () {
    $result = (new ProbeEvidence)->evaluate(f21ObservedResponse(), f21EvidenceDocuments(), '418', 'last-page', 3, false);
    $citation = $result['citations'][0];
    expect($result['unknown_reference'])->toBeFalse()->and($result['documents_identified'])->toBeTrue()
        ->and($result['answer_matches'])->toBeTrue()->and($result['evidence_available'])->toBeTrue()
        ->and($result['evidence_verified'])->toBeFalse()
        ->and($citation['document'])->toBe('last-page')->and($citation['provider_page'])->toBe(1)
        ->and($citation['expected_page'])->toBe(3)->and($citation['page_matches'])->toBeFalse()
        ->and($citation['expected_value_in_source'])->toBeTrue()
        ->and($result['estimated_generation_usd'])->toBeNull()->and($result['usage_valid'])->toBeTrue()
        ->and($result['budget_generation_usd'])->toBe(1203 * 7.5 / 1000000);
});

test('citation composite identity rejects absent forged conflicting or ambiguous identity fields', function (string $case) {
    $response = f21ObservedResponse();
    $documents = f21EvidenceDocuments();
    $citation = &$response['steps'][0]['content'][0]['annotations'][0];
    match ($case) {
        'hash' => $citation['custom_metadata']['sha256'] = str_repeat('0', 64),
        'local' => $citation['custom_metadata']['probe_document'] = 'text',
        'store' => $citation['document_uri'] = 'fileSearchStores/foreign',
        'foreign-document' => $citation['document_uri'] = 'fileSearchStores/foreign/documents/one',
        'name' => $citation['file_name'] = 'text',
        'full-id-conflict' => $citation['file_name'] = 'fileSearchStores/probe-a/documents/last-page',
        'metadata-type' => $citation['custom_metadata'] = 'invalid',
        default => null,
    };
    if ($case === 'full-id-conflict') {
        $citation['document_uri'] = 'fileSearchStores/foreign';
    } elseif ($case === 'missing-metadata') {
        unset($citation['custom_metadata']);
    } elseif ($case === 'missing-hash') {
        unset($citation['custom_metadata']['sha256']);
    } elseif ($case === 'missing-store') {
        unset($citation['document_uri']);
    } elseif ($case === 'ambiguous') {
        $documents['fileSearchStores/probe-a/documents/second'] = array_values($documents)[0];
    }
    $result = (new ProbeEvidence)->evaluate($response, $documents, '418', 'last-page', 3, false);
    expect($result['unknown_reference'])->toBeTrue()->and($result['documents_identified'])->toBeFalse()
        ->and($result['evidence_available'])->toBeFalse();
})->with(['hash', 'local', 'store', 'foreign-document', 'name', 'full-id-conflict', 'metadata-type', 'missing-metadata', 'missing-hash', 'missing-store', 'ambiguous']);

test('document identity is independent of missing or unsupported source text and page', function (string $case) {
    $response = f21ObservedResponse();
    $citation = &$response['steps'][0]['content'][0]['annotations'][0];
    if ($case === 'missing-source') {
        unset($citation['source']);
    } elseif ($case === 'unsupported') {
        $citation['source'] = 'The unrelated value is 1418.';
    } else {
        unset($citation['page_number']);
    }
    $result = (new ProbeEvidence)->evaluate($response, f21EvidenceDocuments(), '418', 'last-page', 3, false);
    expect($result['documents_identified'])->toBeTrue()->and($result['evidence_verified'])->toBeFalse();
    if ($case === 'missing-source') {
        expect($result['evidence_available'])->toBeFalse();
    } elseif ($case === 'unsupported') {
        expect($result['citations'][0]['expected_value_in_source'])->toBeFalse();
    } else {
        expect($result['citations'][0]['provider_page'])->toBeNull()->and($result['citations'][0]['page_matches'])->toBeNull();
    }
})->with(['missing-source', 'unsupported', 'missing-page']);

test('synthetic PDF really has three pages and the retrieved text spans all three', function () {
    $pdf = (new Parser)->parseContent((new ProbeFixtures)->all()['last-page']['bytes']);
    $pages = $pdf->getPages();
    expect($pages)->toHaveCount(3)->and($pages[0]->getText())->not->toContain('418')
        ->and($pages[1]->getText())->not->toContain('418')->and($pages[2]->getText())->toContain('418');
    $source = f21ObservedResponse()['steps'][0]['content'][0]['annotations'][0]['source'];
    foreach ($pages as $page) {
        expect($source)->toContain(trim($page->getText()));
    }
});

test('smoke continues through NEBULA and JSON after an identified citation with a wrong page', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true]);
    f21Provider(profile: 'smoke', observed: true);
    $result = app(FileSearchProbe::class)->execute($data['id'], true, $data['id']);
    expect($result['state'])->toBe('cleaned')->and($result['generations'])->toBe(3)
        ->and($result['results']['last-page']['evaluation']['unknown_reference'])->toBeFalse()
        ->and($result['results']['last-page']['evaluation']['citations'][0]['page_matches'])->toBeFalse()
        ->and($result['results']['absent']['evaluation']['answer_matches'])->toBeTrue()
        ->and($result['results']['json-last-page']['evaluation']['json_valid'])->toBeTrue();
});

test('usage rejects missing negative inconsistent or unsupported counters instead of pricing them', function (string $case) {
    $response = f21ObservedResponse();
    if ($case === 'missing') {
        unset($response['usage']['total_tool_use_tokens']);
    } elseif ($case === 'negative') {
        $response['usage']['total_tool_use_tokens'] = -1;
    } elseif ($case === 'total') {
        $response['usage']['total_tokens'] = 1;
    } elseif ($case === 'type') {
        $response['usage']['total_input_tokens'] = '472';
    } else {
        $response['usage']['input_tokens_by_modality'] = [['modality' => 'image', 'tokens' => 472]];
    }
    $result = (new ProbeEvidence)->evaluate($response, [], '', null, null, false);
    expect($result['usage_valid'])->toBeFalse()->and($result['estimated_generation_usd'])->toBeNull()
        ->and($result['budget_generation_usd'])->toBeNull();
})->with(['missing', 'negative', 'total', 'type', 'modality']);

test('foreign composite citation stops smoke before NEBULA or JSON', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true]);
    f21Provider(function (Request $r) {
        if (str_ends_with($r->url(), '/v1/interactions')) {
            $response = f21ObservedResponse();
            $response['id'] = 'v1_foreign';
            $response['steps'][0]['content'][0]['annotations'][0]['document_uri'] = 'fileSearchStores/foreign';

            return Http::response($response);
        }

        return null;
    }, 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $result = f21Read($this->probeRoot, $data['id']);
    expect($result['state'])->toBe('paused')->and($result['generations'])->toBe(1)
        ->and($result['results']['last-page']['evaluation']['unknown_reference'])->toBeTrue();
});

test('cached usage remains unpriced while its conservative budget allowance is retained', function () {
    $response = f21ObservedResponse();
    $response['usage']['total_cached_tokens'] = 100;
    $result = (new ProbeEvidence)->evaluate($response, [], '', null, null, false);
    expect($result['usage_valid'])->toBeTrue()->and($result['estimated_generation_usd'])->toBeNull()
        ->and($result['cost_status'])->toBe('tool_or_cache_billing_unconfirmed')
        ->and($result['budget_generation_usd'])->toBeGreaterThan(0);
});

test('new smoke records background consent while legacy manifests retain foreground mode', function () {
    $new = app(FileSearchProbe::class)->execute(profile: 'smoke');
    expect($new['execution_mode'])->toBe('background');
    $legacy = $new;
    unset($legacy['execution_mode']);
    f21Save($this->probeRoot, $legacy);
    $again = app(FileSearchProbe::class)->execute($legacy['id']);
    expect($again['execution_mode'])->toBe('foreground')->and($again['plan'])->toBe($new['plan']);
    Http::assertNothingSent();
});

test('background persists identity before GET and resumes by GET without another generation POST', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true, 'gemini.interaction_poll_attempts' => 1]);
    $hold = true;
    $root = $this->probeRoot;
    f21Provider(function (Request $r) use (&$hold, $root, $data) {
        $path = parse_url($r->url(), PHP_URL_PATH);
        if ($hold && str_starts_with($path, '/v1/interactions/')) {
            $saved = f21Read($root, $data['id']);
            expect($saved['interactions']['last-page']['id'])->toBe('v1_last-page')->and($saved['inflight'])->toBeNull();

            return Http::response(['id' => 'v1_last-page', 'status' => 'in_progress']);
        }

        return null;
    }, 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $paused = f21Read($root, $data['id']);
    expect($paused['state'])->toBe('polling_paused')->and($paused['generations'])->toBe(1);
    $hold = false;
    config(['gemini.interaction_poll_attempts' => 15]);
    $done = app(FileSearchProbe::class)->execute($data['id'], true, $data['id']);
    expect($done['state'])->toBe('cleaned')->and($done['generations'])->toBe(3);
    expect(Http::recorded(fn (Request $r) => $r->method() === 'POST' && parse_url($r->url(), PHP_URL_PATH) === '/v1/interactions'))->toHaveCount(3);
    foreach ($done['interactions'] as $record) {
        expect($record['deleted'])->toBeTrue()->and($record['terminal_confirmed'])->toBeTrue();
    }
});

test('background initial reply without a trustworthy ID forbids every automatic resubmission', function (string $case) {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true]);
    f21Provider(function (Request $r) use ($case) {
        if (parse_url($r->url(), PHP_URL_PATH) !== '/v1/interactions') {
            return null;
        }
        if ($case === 'transport') {
            throw new RuntimeException('synthetic-test-key must never appear in diagnostics');
        }

        return Http::response(['id' => $case === 'foreign-url' ? 'https://foreign.invalid/id' : null, 'status' => 'in_progress']);
    }, 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $saved = f21Read($this->probeRoot, $data['id']);
    expect($saved['state'])->toBe('submission_unknown')->and($saved['generations'])->toBe(1)
        ->and($saved['inflight']['label'])->toBe('query-last-page');
    $count = count(Http::recorded());
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    expect(count(Http::recorded()))->toBe($count);
    expect(file_get_contents($this->probeRoot.'/'.$data['id'].'/manifest.json'))->not->toContain('synthetic-test-key');
})->with(['transport', 'missing-id', 'foreign-url']);

test('background records provider states without guessing finalization or continuing automatically', function (string $remote, string $local) {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true]);
    f21Provider(fn (Request $r) => str_contains($r->url(), '/v1/interactions/')
        ? Http::response(['id' => 'v1_last-page', 'status' => $remote, 'model' => 'gemini-4-hydrogen']) : null, 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $saved = f21Read($this->probeRoot, $data['id']);
    expect($saved['state'])->toBe($local)->and($saved['generations'])->toBe(1)
        ->and($saved['interactions']['last-page']['remote_status'])->toBe($remote);
    if (in_array($remote, ['requires_action', 'requires_continuation', 'future_state'], true)) {
        expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
    }
})->with([['failed', 'interaction_failed'], ['cancelled', 'interaction_cancelled'], ['incomplete', 'interaction_incomplete'],
    ['requires_action', 'needs_intervention'], ['requires_continuation', 'needs_intervention'], ['future_state', 'interaction_unknown']]);

test('GET 404 or transport loss preserves the saved ID and blocks cleanup', function (string $case) {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true]);
    f21Provider(function (Request $r) use ($case) {
        if (str_contains($r->url(), '/v1/interactions/')) {
            return $case === '404' ? Http::response([], 404) : throw new RuntimeException('connection lost');
        }

        return null;
    }, 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $saved = f21Read($this->probeRoot, $data['id']);
    expect($saved['interactions']['last-page']['id'])->toBe('v1_last-page')
        ->and($saved['interactions']['last-page']['terminal_confirmed'])->toBeFalse();
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
})->with(['404', 'transport']);

test('zero monitoring window pauses without GET or another POST', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true, 'gemini.interaction_window_seconds' => 0]);
    f21Provider(profile: 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $saved = f21Read($this->probeRoot, $data['id']);
    expect($saved['state'])->toBe('polling_paused')->and($saved['generations'])->toBe(1);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/v1/interactions/'));
});

function f21UncertainQuery(): array
{
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    unset($data['execution_mode']); // Reproduces the historical foreground contract, in an isolated root.
    $data['mode'] = 'real';
    $data['state'] = 'paused';
    $data['model'] = 'gemini-4-hydrogen';
    $data['generations'] = 1;
    $data['reserved_usd'] = 0.22;
    $data['incidents'] = [['code' => 'original_transport_failure', 'detail' => 'remote outcome unknown']];
    $data['stores'] = ['A' => ['name' => 'fileSearchStores/probe-a', 'display_name' => 'f21-'.$data['id'].'-A', 'deleted' => false]];
    $data['inflight'] = ['label' => 'query-last-page', 'outcome' => 'unconfirmed', 'resource' => null];
    $data['generation_attempts'] = [['label' => 'query-last-page', 'request' => ['model' => 'gemini-4-hydrogen', 'store' => false,
        'tools' => [['type' => 'file_search', 'file_search_store_names' => ['fileSearchStores/probe-a']]]]]];

    return $data;
}

test('administrative abandonment is offline audited and never reports remote finalization', function () {
    $data = f21UncertainQuery();
    f21Save($this->probeRoot, $data);
    config(['gemini.allow_real' => true]);
    $result = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], abandon: 'ABANDON:'.$data['id'], actor: 'Local operator', reason: 'Accept unknown response and usage; abandon this synthetic query.');
    expect($result['state'])->toBe('abandoned_unverified')->and($result['incidents'])->toBe($data['incidents'])
        ->and($result['abandonment']['intents'][0])->toBe($data['inflight'])
        ->and($result['abandonment']['remote_finalization_confirmed'])->toBeFalse()
        ->and($result['abandonment']['remote_usage'])->toBe('unknown')->and($result['reserved_usd'])->toBe(0.22);
    Http::assertNothingSent();
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
});

test('abandonment refuses bad confirmation known IDs uploads or non-synthetic resources', function (string $case) {
    $data = f21UncertainQuery();
    if ($case === 'upload') {
        $data['inflight']['label'] = 'upload-finish-last-page';
    }
    if ($case === 'known-id') {
        $data['interactions']['last-page'] = ['id' => 'v1_registered'];
    }
    if ($case === 'hash') {
        $data['fixtures']['last-page']['sha256'] = str_repeat('0', 64);
    }
    if ($case === 'another-intent') {
        $data['unresolved_intents'] = [['label' => 'create-B']];
    }
    f21Save($this->probeRoot, $data);
    config(['gemini.allow_real' => true]);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], abandon: $case === 'confirmation' ? 'wrong' : 'ABANDON:'.$data['id'], actor: 'Operator', reason: 'Explicitly accept unknown remote usage.'))->toThrow(RuntimeException::class);
    expect(f21Read($this->probeRoot, $data['id']))->not->toHaveKey('abandonment');
    Http::assertNothingSent();
})->with(['confirmation', 'upload', 'known-id', 'hash', 'another-intent']);

test('abandoned cleanup preserves unknown inventory and only cleans a confirmed empty owned store', function (bool $unknown) {
    $data = f21UncertainQuery();
    f21Save($this->probeRoot, $data);
    config(['gemini.allow_real' => true]);
    app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], abandon: 'ABANDON:'.$data['id'], actor: 'Operator', reason: 'Accept loss of response and unknown remote usage.');
    $deleted = false;
    Http::fake(function (Request $r) use ($data, $unknown, &$deleted) {
        if (str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/documents')) {
            return Http::response(['documents' => $unknown ? [['name' => 'fileSearchStores/probe-a/documents/unknown']] : []]);
        }
        if ($r->method() === 'DELETE') {
            expect($r['force'])->toBe('false');
            $deleted = true;

            return Http::response([]);
        }

        return $deleted ? Http::response([], 404) : Http::response(['name' => 'fileSearchStores/probe-a', 'displayName' => $data['stores']['A']['display_name']]);
    });
    if ($unknown) {
        expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
    } else {
        $done = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true);
        expect($done['state'])->toBe('abandoned_cleaned')->and($done['incidents'])->toBe($data['incidents'])
            ->and($done['abandonment']['remote_outcome'])->toBe('unknown');
    }
})->with([false, true]);

test('sanitized transport diagnostics retain numeric error categories without original exceptions', function (int $errno, string $kind) {
    config(['gemini.allow_real' => true]);
    $client = app(GeminiClient::class);
    $id = (string) Str::uuid();
    $client->authorize($id, $id);
    Http::fake(function (Request $request, array $options) use ($errno) {
        $psr = new GuzzleHttp\Psr7\Request('GET', 'https://generativelanguage.googleapis.com/?key=synthetic-test-key');
        $options['on_stats'](new TransferStats($psr, null, 45, $errno, ['total_time' => 45, 'url' => 'synthetic-test-key']));
        throw new RuntimeException('synthetic-test-key private exception');
    });
    try {
        $client->request('GET', '/v1beta/models');
        test()->fail('Expected transport failure');
    } catch (GeminiRequestException $e) {
        expect($e->diagnostic['kind'])->toBe($kind)->and($e->diagnostic['curl_errno'])->toBe($errno)
            ->and($e->getPrevious())->toBeNull()->and($e->getMessage())->not->toContain('synthetic-test-key');
    }
})->with([[28, 'timeout_phase_unknown'], [6, 'dns_failure'], [7, 'connection_failure'], [35, 'tls_failure']]);

test('uncertain cancellation resumes by GET without repeating the cancel POST', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true, 'gemini.interaction_poll_attempts' => 0]);
    $cancelFails = true;
    $cancelAttempts = 0;
    f21Provider(function (Request $r) use (&$cancelFails, &$cancelAttempts) {
        $path = parse_url($r->url(), PHP_URL_PATH);
        if (str_ends_with($path, '/cancel')) {
            $cancelAttempts++;
            throw new RuntimeException('lost cancel acknowledgment');
        }
        if (! $cancelFails && str_starts_with($path, '/v1/interactions/')) {
            return Http::response(['id' => 'v1_last-page', 'model' => 'gemini-4-hydrogen', 'status' => 'cancelled']);
        }

        return null;
    }, 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    config(['gemini.interaction_poll_attempts' => 15]);
    $confirm = 'CANCEL:'.$data['id'].':last-page';
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], cancelQuery: 'last-page', cancelConfirmation: $confirm))->toThrow(RuntimeException::class);
    expect(f21Read($this->probeRoot, $data['id'])['state'])->toBe('cancellation_uncertain');
    $count = count(Http::recorded());
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    expect(count(Http::recorded()))->toBe($count);
    $cancelFails = false;
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], cancelQuery: 'last-page', cancelConfirmation: $confirm))->toThrow(RuntimeException::class);
    $saved = f21Read($this->probeRoot, $data['id']);
    expect($saved['state'])->toBe('interaction_cancelled')->and($saved['interactions']['last-page']['terminal_confirmed'])->toBeTrue()
        ->and($saved['inflight'])->toBeNull()->and($saved['generations'])->toBe(1);
    expect($cancelAttempts)->toBe(1);
});

test('cancel acknowledgement followed by GET 404 never confirms termination', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true, 'gemini.interaction_poll_attempts' => 0]);
    f21Provider(function (Request $r) {
        $path = parse_url($r->url(), PHP_URL_PATH);
        if (str_ends_with($path, '/cancel')) {
            return Http::response(['id' => 'v1_last-page', 'status' => 'cancelled']);
        }
        if (str_starts_with($path, '/v1/interactions/')) {
            return Http::response([], 404);
        }

        return null;
    }, 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    config(['gemini.interaction_poll_attempts' => 15]);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], cancelQuery: 'last-page', cancelConfirmation: 'CANCEL:'.$data['id'].':last-page'))->toThrow(RuntimeException::class);
    $saved = f21Read($this->probeRoot, $data['id']);
    expect($saved['state'])->toBe('interaction_unknown')->and($saved['interactions']['last-page']['terminal_confirmed'])->toBeFalse()
        ->and($saved['interactions']['last-page']['cancellation_response']['status'])->toBe('cancelled');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true))->toThrow(RuntimeException::class);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
});

test('lost interaction DELETE response is recovered explicitly before store cleanup', function (bool $remoteDeleted) {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true]);
    $lost = false;
    $deleteAttempts = 0;
    f21Provider(function (Request $r) use (&$lost, &$deleteAttempts, $remoteDeleted) {
        $path = parse_url($r->url(), PHP_URL_PATH);
        if ($path === '/v1/interactions/v1_last-page') {
            if ($r->method() === 'DELETE') {
                $deleteAttempts++;
            }
            if ($r->method() === 'DELETE' && ! $lost) {
                $lost = true;
                throw new RuntimeException('delete response lost');
            }
            if ($lost && $remoteDeleted && $r->method() === 'GET') {
                return Http::response([], 404);
            }
        }

        return null;
    }, 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $saved = f21Read($this->probeRoot, $data['id']);
    expect($saved['results'])->toHaveCount(3)->and($saved['stores']['A']['deleted'])->toBeFalse();
    $done = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true);
    expect($done['state'])->toBe('cleaned')->and($done['interactions']['last-page']['deleted'])->toBeTrue();
    expect($deleteAttempts)->toBe($remoteDeleted ? 1 : 2);
})->with([false, true]);

test('administrative CLI requires explicit confirmation and never combines abandonment with cleanup', function () {
    $data = f21UncertainQuery();
    f21Save($this->probeRoot, $data);
    expect(Artisan::call('gemini:file-search-probe', ['--run' => $data['id'], '--abandon' => 'ABANDON:'.$data['id'], '--actor' => 'Operator', '--reason' => 'Unknown result accepted.']))->toBe(1);
    config(['gemini.allow_real' => true]);
    expect(Artisan::call('gemini:file-search-probe', ['--run' => $data['id'], '--real' => true, '--authorize' => $data['id'], '--abandon' => 'ABANDON:'.$data['id'], '--cleanup' => true, '--actor' => 'Operator', '--reason' => 'Unknown result accepted.']))->toBe(1);
    expect(Artisan::call('gemini:file-search-probe', ['--run' => $data['id'], '--real' => true, '--authorize' => $data['id'], '--abandon' => 'ABANDON:'.$data['id'], '--actor' => 'Operator', '--reason' => 'Unknown result and usage accepted for this synthetic probe.']))->toBe(0);
    expect(Artisan::output())->toContain('State: abandoned_unverified');
    Http::assertNothingSent();
});

test('abandonment permits only recorded owned document chunks and the empty store to be removed', function () {
    $data = f21UncertainQuery();
    $doc = 'fileSearchStores/probe-a/documents/one';
    $data['uploads']['last-page'] = ['document' => $doc, 'active' => true, 'operation' => ['name' => 'fileSearchStores/probe-a/upload/operations/one', 'done' => true, 'response' => ['documentName' => $doc]]];
    f21Save($this->probeRoot, $data);
    config(['gemini.allow_real' => true]);
    app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], abandon: 'ABANDON:'.$data['id'], actor: 'Operator', reason: 'Accept unknown response and usage for this synthetic query.');
    f21CleanupProvider($data, ['one']);
    $done = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], true);
    expect($done['state'])->toBe('abandoned_cleaned')->and($done['cleanup_documents'][$doc]['state'])->toBe('deleted')
        ->and($done['incidents'])->toBe($data['incidents'])->and($done['abandonment']['remote_finalization_confirmed'])->toBeFalse();
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/documents/one') && $r['force'] === 'true');
});

test('cleanup refuses a contradictory active status even after an earlier completed response', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true]);
    $posts = 0;
    f21Provider(function (Request $r) use (&$posts) {
        $path = parse_url($r->url(), PHP_URL_PATH);
        if ($path === '/v1/interactions') {
            $posts++;
        }
        if ($posts === 3 && $path === '/v1/interactions/v1_last-page' && $r->method() === 'GET') {
            return Http::response(['id' => 'v1_last-page', 'status' => 'in_progress', 'model' => 'gemini-4-hydrogen']);
        }

        return null;
    }, 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $saved = f21Read($this->probeRoot, $data['id']);
    expect($saved['results'])->toHaveCount(3)->and($saved['interactions']['last-page']['terminal_confirmed'])->toBeFalse();
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
});

test('mismatched interaction GET identity or model is never used to continue or clean', function (string $case) {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true]);
    f21Provider(fn (Request $r) => str_contains($r->url(), '/v1/interactions/') ? Http::response([
        'id' => $case === 'id' ? 'foreign-id' : 'v1_last-page', 'status' => 'completed', 'model' => $case === 'model' ? 'gemini-3.8-flash' : 'gemini-4-hydrogen']) : null, 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $saved = f21Read($this->probeRoot, $data['id']);
    expect($saved['state'])->toBe('interaction_unknown')->and($saved['generations'])->toBe(1)
        ->and($saved['interactions']['last-page']['id'])->toBe('v1_last-page');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'foreign-id') || $r->method() === 'DELETE');
})->with(['id', 'model']);

test('empty administrative options fail instead of falling through to generation', function (string $option) {
    $data = f21UncertainQuery();
    f21Save($this->probeRoot, $data);
    config(['gemini.allow_real' => true]);
    expect(Artisan::call('gemini:file-search-probe', ['--real' => true, '--run' => $data['id'], '--authorize' => $data['id'], $option => '']))->toBe(1);
    Http::assertNothingSent();
})->with(['--abandon', '--cancel-query']);

test('installed Guzzle timeout classes are classified without retaining their sensitive payload', function (string $class, string $kind) {
    config(['gemini.allow_real' => true]);
    $client = app(GeminiClient::class);
    $id = (string) Str::uuid();
    $client->authorize($id, $id);
    Http::fake(function () use ($class) {
        $request = new GuzzleHttp\Psr7\Request('GET', 'https://generativelanguage.googleapis.com/?key=synthetic-test-key');
        throw $class === ResponseTimeoutException::class
            ? new $class('synthetic-test-key', $request, new Response(200))
            : new $class('synthetic-test-key', $request);
    });
    try {
        $client->request('GET', '/v1beta/models');
        test()->fail('Expected timeout');
    } catch (GeminiRequestException $e) {
        expect($e->diagnostic['kind'])->toBe($kind)->and($e->getPrevious())->toBeNull()
            ->and(json_encode($e->diagnostic))->not->toContain('synthetic-test-key');
    }
})->with([[ConnectTimeoutException::class, 'connect_timeout'], [NetworkTimeoutException::class, 'timeout_before_headers'], [ResponseTimeoutException::class, 'response_timeout_after_headers']]);

test('new full preparation uses background without changing scenarios or historical foreground mode', function () {
    expect(Artisan::call('gemini:file-search-probe', ['--profile' => 'full']))->toBe(0);
    expect(Artisan::output())->toContain('Execution: background', 'Requests: 0; generations: 0');
    $manifest = glob($this->probeRoot.'/*/manifest.json')[0];
    $data = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
    expect($data['execution_mode'])->toBe('background')->and($data['profile'])->toBe('full')
        ->and($data['fixtures'])->toHaveCount(6)->and($data['plan'])->toHaveCount(12)
        ->and(array_values(array_unique(array_column($data['fixtures'], 'store'))))->toBe(['A', 'B'])
        ->and($data['plan'])->toBe(app(FileSearchProbe::class)->questions('full'));
    $again = app(FileSearchProbe::class)->execute($data['id']);
    expect($again['fixtures'])->toBe($data['fixtures'])->and($again['plan'])->toBe($data['plan'])
        ->and($again['execution_mode'])->toBe('background');
    $legacy = f21PrepareLegacyFull();
    unset($legacy['execution_mode']);
    f21Save($this->probeRoot, $legacy);
    expect(app(FileSearchProbe::class)->execute($legacy['id'])['execution_mode'])->toBe('foreground');
    Http::assertNothingSent();
});

test('full background preserves isolation results consumption and pages and resumes capped cleanup explicitly', function (bool $wrongPage) {
    $data = app(FileSearchProbe::class)->execute(profile: 'full');
    config(['gemini.allow_real' => true]);
    f21Provider(observed: $wrongPage);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $paused = f21Read($this->probeRoot, $data['id']);
    expect($paused['state'])->toBe('paused')->and($paused['generations'])->toBe(12)
        ->and($paused['summary']['answers_matching'])->toBe(12)->and($paused['results'])->toHaveCount(12)
        ->and($paused['interactions'])->toHaveCount(12)->and($paused['cleanup_requests'])->toBe(30)
        ->and(array_filter($paused['interactions'], fn ($record) => $record['deleted']))->toHaveCount(10)
        ->and($paused['stores']['A']['deleted'])->toBeFalse()->and($paused['stores']['B']['deleted'])->toBeFalse()
        ->and($paused['incidents'][0]['detail'])->toContain('Cleanup request cap reached');
    $done = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], cleanup: true);
    expect($done['state'])->toBe('cleaned')->and($done['cleanup_requests'])->toBe(60)
        ->and($done['reserved_usd'])->toBeGreaterThan(2.51)->toBeLessThan(2.53)
        ->and($done['stores']['A']['deleted'])->toBeTrue()->and($done['stores']['B']['deleted'])->toBeTrue();
    foreach ($done['plan'] as $question) {
        $query = $question['id'];
        $result = $done['results'][$query];
        $record = $done['interactions'][$query];
        expect($result['evaluation']['answer_matches'])->toBeTrue()->and($result['evaluation']['unknown_reference'])->toBeFalse()
            ->and($result['request']['background'])->toBeTrue()->and($result['request']['store'])->toBeTrue()
            ->and($result['request']['tools'][0]['file_search_store_names'])->toBe([$done['stores'][$question['store']]['name']])
            ->and($record['terminal_confirmed'])->toBeTrue()->and($record['deleted'])->toBeTrue()
            ->and($result['raw_response']['id'])->toBe($record['id']);
    }
    foreach (['isolation-A', 'isolation-B', 'absent'] as $query) {
        expect($done['results'][$query]['evaluation']['response_text'])->toBe('NOT_FOUND');
    }
    $citation = $done['results']['last-page']['evaluation']['citations'][0];
    expect($citation['provider_page'])->toBe($wrongPage ? 1 : 3)->and($citation['expected_page'])->toBe(3)
        ->and($citation['page_matches'])->toBe(! $wrongPage)->and($citation['evidence_verified'])->toBeFalse();
    if ($wrongPage) {
        expect($done['results']['last-page']['evaluation']['estimated_generation_usd'])->toBeNull()
            ->and($done['results']['last-page']['evaluation']['usage']['total_tool_use_tokens'])->toBe(613);
    }
    expect(Http::recorded(fn (Request $r) => $r->method() === 'POST' && parse_url($r->url(), PHP_URL_PATH) === '/v1/interactions'))->toHaveCount(12);
    $requests = count(Http::recorded());
    expect(app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], cleanup: true)['state'])->toBe('cleaned');
    expect(count(Http::recorded()))->toBe($requests);
})->with([false, true]);

test('full background resumes a saved second interaction after the shared poll limit without another POST', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'full');
    config(['gemini.allow_real' => true, 'gemini.interaction_poll_attempts' => 1]);
    $root = $this->probeRoot;
    f21Provider(function (Request $request) use ($root, $data) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($request->method() === 'GET' && str_starts_with($path, '/v1/interactions/')) {
            $saved = f21Read($root, $data['id']);
            if (str_starts_with($saved['last_request'], 'interaction-get-')) {
                expect(in_array(basename($path), array_column($saved['interactions'], 'id'), true))->toBeTrue()
                    ->and($saved['inflight'])->toBeNull();
            }
        }

        return null;
    });
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $paused = f21Read($this->probeRoot, $data['id']);
    expect($paused['state'])->toBe('polling_paused')->and($paused['generations'])->toBe(2)
        ->and($paused['results'])->toHaveCount(1)->and($paused['interactions']['table']['id'])->toBe('v1_table');
    config(['gemini.interaction_poll_attempts' => 15]);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $ready = f21Read($this->probeRoot, $data['id']);
    expect($ready['results'])->toHaveCount(12)->and($ready['generations'])->toBe(12)
        ->and($ready['interactions']['table']['id'])->toBe($paused['interactions']['table']['id']);
    expect(app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], cleanup: true)['state'])->toBe('cleaned');
    expect(Http::recorded(fn (Request $r) => $r->method() === 'POST' && parse_url($r->url(), PHP_URL_PATH) === '/v1/interactions'))->toHaveCount(12);
});

test('full background preserves known identity after GET uncertainty and resumes without duplicating it', function (string $failure) {
    $data = app(FileSearchProbe::class)->execute(profile: 'full');
    config(['gemini.allow_real' => true]);
    $interrupted = true;
    f21Provider(function (Request $r) use (&$interrupted, $failure) {
        if ($interrupted && parse_url($r->url(), PHP_URL_PATH) === '/v1/interactions/v1_text') {
            return $failure === '404' ? Http::response([], 404) : throw new RuntimeException('simulated transport interruption');
        }

        return null;
    });
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $paused = f21Read($this->probeRoot, $data['id']);
    expect($paused['state'])->toBe($failure === '404' ? 'interaction_unknown' : 'polling_paused')
        ->and($paused['generations'])->toBe(1)->and($paused['interactions']['text']['id'])->toBe('v1_text')
        ->and($paused['interactions']['text']['terminal_confirmed'])->toBeFalse();
    $interrupted = false;
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $done = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], cleanup: true);
    expect($done['state'])->toBe('cleaned')->and($done['generations'])->toBe(12);
    expect(Http::recorded(fn (Request $r) => $r->method() === 'POST' && parse_url($r->url(), PHP_URL_PATH) === '/v1/interactions'))->toHaveCount(12);
})->with(['404', 'transport']);

test('full background never resubmits a middle query whose initial creation response was lost', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'full');
    config(['gemini.allow_real' => true]);
    $encodingQuestion = app(FileSearchProbe::class)->questions('full')[3]['question'];
    f21Provider(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH) === '/v1/interactions' && $r['input'] === $encodingQuestion
        ? throw new RuntimeException('simulated lost initial response') : null);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $paused = f21Read($this->probeRoot, $data['id']);
    expect($paused['state'])->toBe('submission_unknown')->and($paused['generations'])->toBe(4)
        ->and($paused['results'])->toHaveCount(3)->and($paused['interactions'])->toHaveCount(3)
        ->and($paused['inflight']['label'])->toBe('query-encoding');
    $count = count(Http::recorded());
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    expect(count(Http::recorded()))->toBe($count);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], cleanup: true))->toThrow(RuntimeException::class);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
});

test('full background rejects a citation from store B during a query restricted to store A', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'full');
    config(['gemini.allow_real' => true]);
    f21Provider(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH) === '/v1/interactions/v1_text'
        ? Http::response(['id' => 'v1_text', 'model' => 'gemini-4-hydrogen', 'status' => 'completed',
            'usage' => ['total_input_tokens' => 100, 'total_output_tokens' => 12, 'total_thought_tokens' => 4, 'total_tool_use_tokens' => 0],
            'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => '731', 'annotations' => [
                ['type' => 'file_citation', 'file_name' => 'fileSearchStores/probe-b/documents/isolation', 'source' => 'Synthetic source: 731', 'page_number' => 1],
            ]]]]]]) : null);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $paused = f21Read($this->probeRoot, $data['id']);
    expect($paused['generations'])->toBe(1)->and($paused['results']['text']['evaluation']['answer_matches'])->toBeTrue()
        ->and($paused['results']['text']['evaluation']['unknown_reference'])->toBeTrue()
        ->and($paused['results']['text']['evaluation']['evidence_available'])->toBeFalse();
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
});

test('full negative isolation control records an invented value as a mismatch without manufacturing evidence', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'full');
    config(['gemini.allow_real' => true]);
    $wrongReplySent = false;
    f21Provider(function (Request $r) use (&$wrongReplySent) {
        if (! $wrongReplySent && parse_url($r->url(), PHP_URL_PATH) === '/v1/interactions/v1_isolation-A' && $r->method() === 'GET') {
            $wrongReplySent = true;

            return Http::response(['id' => 'v1_isolation-A', 'model' => 'gemini-4-hydrogen', 'status' => 'completed',
                'usage' => ['total_input_tokens' => 100, 'total_output_tokens' => 12, 'total_thought_tokens' => 4, 'total_tool_use_tokens' => 0],
                'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => '629']]]]]);
        }

        return null;
    });
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $done = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], cleanup: true);
    expect($done['summary']['answers_matching'])->toBe(11)
        ->and($done['results']['isolation-A']['evaluation']['answer_matches'])->toBeFalse()
        ->and($done['results']['isolation-A']['evaluation']['evidence_available'])->toBeFalse()
        ->and($done['results']['isolation-A']['evaluation']['evidence_verified'])->toBeFalse();
});

test('full background consumption prevents the next generation but does not prevent safe explicit cleanup', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'full');
    config(['gemini.allow_real' => true]);
    $highUsage = true;
    f21Provider(function (Request $r) use (&$highUsage) {
        return $highUsage && parse_url($r->url(), PHP_URL_PATH) === '/v1/interactions/v1_text' && $r->method() === 'GET'
            ? Http::response(['id' => 'v1_text', 'model' => 'gemini-4-hydrogen', 'status' => 'completed',
                'usage' => ['total_input_tokens' => 2000000, 'total_output_tokens' => 0, 'total_thought_tokens' => 0, 'total_tool_use_tokens' => 1],
                'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => '731']]]]]) : null;
    });
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    $paused = f21Read($this->probeRoot, $data['id']);
    expect($paused['generations'])->toBe(1)->and($paused['results']['text']['evaluation']['estimated_generation_usd'])->toBeNull()
        ->and($paused['results']['text']['evaluation']['budget_generation_usd'])->toBeGreaterThan(3);
    $highUsage = false;
    $done = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], cleanup: true);
    expect($done['state'])->toBe('cleaned')->and($done['generations'])->toBe(1);
});

test('full generation ceiling stays fourteen even if configuration is raised', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'full');
    $data['generations'] = 14;
    f21Save($this->probeRoot, $data);
    config(['gemini.allow_real' => true, 'gemini.max_generations' => 100]);
    f21Provider();
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id']))->toThrow(RuntimeException::class);
    expect(f21Read($this->probeRoot, $data['id'])['generations'])->toBe(14);
    Http::assertNotSent(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH) === '/v1/interactions');
});

test('terminal failure acceptance is local explicit auditable and preserves every historical field', function () {
    $failed = f21FailedIsolationRun();
    $sent = count(Http::recorded());
    config(['gemini.allow_real' => false]);
    $accepted = f21AcceptFailure($failed);
    expect(count(Http::recorded()))->toBe($sent)
        ->and($accepted['state'])->toBe('failure_accepted')
        ->and($accepted['results'])->toBe($failed['results'])
        ->and($accepted['interactions'])->toBe($failed['interactions'])
        ->and($accepted['generation_attempts'])->toBe($failed['generation_attempts'])
        ->and($accepted['reserved_usd'])->toBe($failed['reserved_usd'])
        ->and($accepted['accepted_failures']['isolation-A']['usage_status'])->toBe('unknown')
        ->and($accepted['summary']['technical_failures'])->toBe(1)
        ->and($accepted['summary']['pending'])->toBe(5);
    expect(f21AcceptFailure($accepted)['accepted_failures'])->toBe($accepted['accepted_failures']);
});

test('failure acceptance rejects missing confirmation actor unsafe response and uncertain outcome', function (string $invalid) {
    $data = f21FailedIsolationRun();
    $confirmation = 'ACCEPT-FAILURE:'.$data['id'].':isolation-A';
    $actor = 'Operator';
    if ($invalid === 'confirmation') {
        $confirmation = 'wrong';
    } elseif ($invalid === 'actor') {
        $actor = '';
    } elseif ($invalid === 'error') {
        $data['interactions']['isolation-A']['last_response']['errors'][0]['code'] = 'OTHER';
    } elseif ($invalid === 'terminal') {
        $data['interactions']['isolation-A']['terminal_confirmed'] = false;
    } elseif ($invalid === 'id') {
        $data['interactions']['isolation-A']['last_response']['id'] = 'unknown';
    } elseif ($invalid === 'inflight') {
        $data['inflight'] = ['label' => 'query-isolation-A'];
    } elseif ($invalid === 'fixture') {
        $data['fixtures']['scan']['sha256'] = 'changed';
    }
    f21Save($this->probeRoot, $data);
    $sent = count(Http::recorded());
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], acceptFailure: 'isolation-A',
        failureConfirmation: $confirmation, actor: $actor, reason: 'Accept terminal synthetic failure.'))->toThrow(RuntimeException::class);
    $saved = f21Read($this->probeRoot, $data['id']);
    expect($saved)->not->toHaveKey('accepted_failures')->and(count(Http::recorded()))->toBe($sent)
        ->and($saved['results'])->toBe($data['results']);
})->with(['confirmation', 'actor', 'error', 'terminal', 'id', 'inflight', 'fixture']);

test('accepted terminal failure resumes only five pending queries one at a time without replay and cleans in stages', function () {
    $failed = f21FailedIsolationRun();
    $accepted = f21AcceptFailure($failed);
    config(['gemini.max_generations' => 12]);
    foreach (['isolation-B', 'absent', 'json-table', 'json-encoding', 'json-last-page'] as $index => $query) {
        $done = app(FileSearchProbe::class)->execute($failed['id'], true, $failed['id'], step: true);
        expect($done['results'])->toHaveKey($query)->toHaveCount(7 + $index)
            ->and($done['generations'])->toBe(8 + $index)
            ->and($done['accepted_failures'])->toBe($accepted['accepted_failures'])
            ->and($done['interactions']['isolation-A'])->toBe($failed['interactions']['isolation-A']);
        foreach ($failed['results'] as $id => $result) {
            expect($done['results'][$id])->toBe($result);
        }
        expect($done)->not->toHaveKey('cleanup_requests');
    }
    expect($done['state'])->toBe('completed_with_technical_failures')
        ->and($done['summary']['pending'])->toBe(0)->and($done['summary']['technical_failures'])->toBe(1)
        ->and($done['summary']['queries'])->toBe(11)->and($done['reserved_usd'])->toBeGreaterThan(2.51)->toBeLessThan(2.53);
    $sent = count(Http::recorded());
    expect(app(FileSearchProbe::class)->execute($failed['id'], true, $failed['id'], step: true)['state'])->toBe('completed_with_technical_failures');
    expect(count(Http::recorded()))->toBe($sent);
    expect(fn () => app(FileSearchProbe::class)->execute($failed['id'], true, $failed['id'], cleanup: true))->toThrow(RuntimeException::class);
    $done = app(FileSearchProbe::class)->execute($failed['id'], true, $failed['id'], cleanup: true);
    expect($done['state'])->toBe('cleaned')->and($done['cleanup_invocations'])->toBe(2)
        ->and($done['cleanup_requests'])->toBe(60)->and($done['results'])->toHaveCount(11);
    expect(Http::recorded(fn (Request $r) => $r->method() === 'POST' && parse_url($r->url(), PHP_URL_PATH) === '/v1/interactions'))->toHaveCount(12);
});

test('HTTP pacing persists across processes and runs and records safe request timestamps', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true, 'gemini.interaction_poll_attempts' => 1]);
    f21Provider(profile: 'smoke');
    $done = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], step: true);
    $events = $done['http_events'];
    foreach ($events as $i => $event) {
        expect($event)->toHaveKeys(['started_at', 'finished_at']);
        if ($i > 0) {
            expect(strtotime($event['started_at']) - strtotime($events[$i - 1]['finished_at']))->toBeGreaterThanOrEqual(20);
        }
    }
    $last = end($events);
    $clock = app(ProbeClock::class);
    $fresh = new ProbeHttpPacer($clock);
    $fresh->begin(15);
    expect($clock->now() - strtotime($last['finished_at']))->toBeGreaterThanOrEqual(20);
    $fresh->finish();
    $rate = json_decode(file_get_contents($this->probeRoot.'/http-rate.json'), true);
    expect($rate)->toHaveKeys(['next_allowed_at'])->not->toHaveKey('api_key');
    $another = new ProbeHttpPacer($clock);
    $before = $clock->now();
    $another->begin(15);
    expect($clock->now() - $before)->toBeGreaterThanOrEqual(20);
    $another->finish();
});

test('pacing cannot spend a monitoring window or a request counter before a GET and resumes same ID', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true, 'gemini.interaction_poll_attempts' => 0]);
    f21Provider(profile: 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], step: true))->toThrow(RuntimeException::class);
    $paused = f21Read($this->probeRoot, $data['id']);
    config(['gemini.interaction_poll_attempts' => 15, 'gemini.interaction_window_seconds' => 10]);
    app(ProbeClock::class)->advanceMonitoring = true;
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], step: true))->toThrow(RuntimeException::class);
    $again = f21Read($this->probeRoot, $data['id']);
    expect($again['state'])->toBe('polling_paused')->and($again['requests'])->toBe($paused['requests'])
        ->and($again['interactions']['last-page']['id'])->toBe($paused['interactions']['last-page']['id']);
    config(['gemini.interaction_window_seconds' => 180]);
    $done = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], step: true);
    expect($done['generations'])->toBe(1)->and($done['results'])->toHaveCount(1);
});

test('a new terminal resource failure stops pending queries even after an accepted failure', function () {
    $data = f21FailedIsolationRun();
    f21AcceptFailure($data);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['*/v1/interactions' => Http::response(['id' => 'v1_isolation-B', 'model' => 'gemini-4-hydrogen',
        'status' => 'failed', 'errors' => [['code' => 'RESOURCE_EXHAUSTED']]])]);
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], step: true))->toThrow(RuntimeException::class);
    $saved = f21Read($this->probeRoot, $data['id']);
    expect($saved['state'])->toBe('interaction_failed')->and($saved['generations'])->toBe(8)
        ->and($saved['results'])->toBe($data['results'])->and($saved)->not->toHaveKey('cleanup_requests')
        ->and($saved['interactions'])->not->toHaveKey('absent');
});

test('fourth cleanup invocation is blocked before network and closed cleanup is a no op', function () {
    $data = f21FailedIsolationRun();
    $data['cleanup_invocations'] = 3;
    f21Save($this->probeRoot, $data);
    $sent = count(Http::recorded());
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], cleanup: true))->toThrow(RuntimeException::class);
    expect(count(Http::recorded()))->toBe($sent);
    $data['state'] = 'cleaned';
    f21Save($this->probeRoot, $data);
    expect(app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], cleanup: true)['cleanup_invocations'])->toBe(3);
    expect(count(Http::recorded()))->toBe($sent);
});

test('pacing preserves uncertain reservations after interruption and rejects concurrent or corrupt journals', function () {
    app(FileSearchProbe::class)->execute();
    $clock = app(ProbeClock::class);
    $first = new ProbeHttpPacer($clock);
    $first->begin(45);
    $started = $clock->now();
    $second = new ProbeHttpPacer($clock);
    expect(fn () => $second->begin(15))->toThrow(RuntimeException::class);
    $first->release(); // Simulate a process stopping without receiving the HTTP response.
    $second->begin(15);
    expect($clock->now() - $started)->toBeGreaterThanOrEqual(65);
    $second->finish();
    file_put_contents($this->probeRoot.'/http-rate.json', '{bad json');
    expect(fn () => (new ProbeHttpPacer($clock))->begin(15))->toThrow(RuntimeException::class);
});

test('real monitoring window expires during paced GETs without another POST and recovers next invocation', function () {
    $data = app(FileSearchProbe::class)->execute(profile: 'smoke');
    config(['gemini.allow_real' => true, 'gemini.interaction_poll_attempts' => 0]);
    $hold = true;
    f21Provider(function (Request $request) use (&$hold) {
        if ($hold && $request->method() === 'GET' && str_ends_with($request->url(), '/v1/interactions/v1_last-page')) {
            return Http::response(['id' => 'v1_last-page', 'status' => 'in_progress']);
        }

        return null;
    }, 'smoke');
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], step: true))->toThrow(RuntimeException::class);
    app(ProbeClock::class)->advanceMonitoring = true;
    config(['gemini.interaction_poll_attempts' => 15, 'gemini.interaction_window_seconds' => 45]);
    $before = app(ProbeClock::class)->monotonic();
    expect(fn () => app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], step: true))->toThrow(RuntimeException::class);
    expect(app(ProbeClock::class)->monotonic() - $before)->toBeLessThanOrEqual(45);
    $paused = f21Read($this->probeRoot, $data['id']);
    expect($paused['generations'])->toBe(1)->and($paused['state'])->toBe('polling_paused');
    $hold = false;
    config(['gemini.interaction_window_seconds' => 180]);
    $done = app(FileSearchProbe::class)->execute($data['id'], true, $data['id'], step: true);
    expect($done['results'])->toHaveCount(1)->and($done['generations'])->toBe(1);
});

test('failure CLI action cannot combine local acceptance with real execution or another query', function () {
    $data = f21FailedIsolationRun();
    $sent = count(Http::recorded());
    expect(Artisan::call('gemini:file-search-probe', ['--run' => $data['id'], '--accept-failure' => 'isolation-A',
        '--confirm-failure' => 'ACCEPT-FAILURE:'.$data['id'].':isolation-A', '--actor' => 'Operator',
        '--reason' => 'Terminal synthetic failure accepted.', '--real' => true]))->toBe(1);
    expect(Artisan::call('gemini:file-search-probe', ['--run' => $data['id'], '--accept-failure' => 'isolation-B',
        '--confirm-failure' => 'ACCEPT-FAILURE:'.$data['id'].':isolation-B', '--actor' => 'Operator',
        '--reason' => 'Terminal synthetic failure accepted.']))->toBe(1);
    expect(Artisan::call('gemini:file-search-probe', ['--run' => $data['id'], '--accept-failure' => 'isolation-A',
        '--confirm-failure' => 'ACCEPT-FAILURE:'.$data['id'].':isolation-A', '--actor' => 'Operator',
        '--reason' => 'Terminal synthetic failure accepted.']))->toBe(0);
    expect(count(Http::recorded()))->toBe($sent);
});

test('second terminal failure acceptance is specific local idempotent and preserves both raw failures', function () {
    $before = f21PartialCandidate(false);
    $sent = count(Http::recorded());
    config(['gemini.allow_real' => false, 'gemini.api_key' => '']);
    $accepted = f21AcceptSecondFailure($before);
    expect($accepted['accepted_failures'])->toHaveCount(2)
        ->and($accepted['accepted_failures']['isolation-A'])->toBe($before['accepted_failures']['isolation-A'])
        ->and($accepted['accepted_failures']['json-encoding']['actor'])->toBe('responsable-F2.1')
        ->and($accepted['accepted_failures']['json-encoding']['usage_status'])->toBe('unknown');
    foreach (['results', 'interactions', 'incidents', 'generation_attempts', 'requests', 'generations', 'reserved_usd'] as $key) {
        expect($accepted[$key])->toBe($before[$key]);
    }
    expect(f21AcceptSecondFailure($accepted))->toBe($accepted)->and(count(Http::recorded()))->toBe($sent);
});

test('partial closure is local auditable idempotent and separates omitted queries from failures', function () {
    $before = f21PartialCandidate();
    config(['gemini.allow_real' => false, 'gemini.api_key' => '']);
    $sent = count(Http::recorded());
    $closed = f21ClosePartial($before);
    expect($closed['state'])->toBe('partially_closed')->and($closed['partial_closure']['generations_blocked'])->toBeTrue()
        ->and($closed['not_executed']['json-last-page']['outcome'])->toBe('not_executed')
        ->and($closed['summary']['completed'])->toBe(9)->and($closed['summary']['technical_failures'])->toBe(2)
        ->and($closed['summary']['accepted_technical_failures'])->toBe(2)->and($closed['summary']['not_executed'])->toBe(1)
        ->and($closed['summary']['pending'])->toBe(0)->and($closed['summary']['answers_matching'])->toBe(6)
        ->and($closed['summary']['format_discrepancies'])->toBe(['table'])
        ->and($closed['summary']['retrieval_failures'])->toBe(['scan', 'encoding'])
        ->and($closed['summary']['page_discrepancies'])->toBe(['last-page'])
        ->and($closed['summary']['verdict'])->toBe('partially_executed_not_fully_passed');
    foreach (['results', 'interactions', 'incidents', 'generation_attempts', 'requests', 'generations', 'reserved_usd'] as $key) {
        expect($closed[$key])->toBe($before[$key]);
    }
    expect(f21ClosePartial($closed))->toBe($closed)
        ->and(app(FileSearchProbe::class)->execute($closed['id']))->toBe($closed)
        ->and(count(Http::recorded()))->toBe($sent);
});

test('partial closure rejects incomplete acceptance unexecuted evidence changes and unknown provenance atomically', function (string $invalid) {
    $data = f21PartialCandidate();
    if ($invalid === 'acceptance') {
        unset($data['accepted_failures']['json-encoding']);
    } elseif ($invalid === 'pending-id') {
        $data['interactions']['json-last-page'] = ['id' => 'unexpected'];
    } elseif ($invalid === 'pending-attempt') {
        $data['generation_attempts'][10]['label'] = 'query-json-last-page';
    } elseif ($invalid === 'terminal') {
        $data['interactions']['json-encoding']['terminal_confirmed'] = false;
    } elseif ($invalid === 'provenance') {
        $data['results']['text']['evaluation']['unknown_reference'] = true;
    } elseif ($invalid === 'response') {
        $data['interactions']['json-encoding']['last_response']['errors'][0]['message'] = 'changed';
    } elseif ($invalid === 'result') {
        unset($data['results']['text']);
    }
    f21Save($this->probeRoot, $data);
    $path = $this->probeRoot.'/'.$data['id'].'/manifest.json';
    $hash = hash_file('sha256', $path);
    $sent = count(Http::recorded());
    expect(fn () => f21ClosePartial($data))->toThrow(RuntimeException::class);
    expect(hash_file('sha256', $path))->toBe($hash)->and(count(Http::recorded()))->toBe($sent);
})->with(['acceptance', 'pending-id', 'pending-attempt', 'terminal', 'provenance', 'response', 'result']);

test('partially closed run rejects subsequent generation cancellation and abandonment without changing closure', function () {
    $closed = f21ClosePartial(f21PartialCandidate());
    $sent = count(Http::recorded());
    foreach ([[], ['step' => true], ['cancelQuery' => 'json-last-page', 'cancelConfirmation' => 'CANCEL:'.$closed['id'].':json-last-page'],
        ['abandon' => 'ABANDON:'.$closed['id'], 'actor' => 'Operator', 'reason' => 'Do not reopen a closed execution.']] as $options) {
        expect(fn () => app(FileSearchProbe::class)->execute($closed['id'], true, $closed['id'], ...$options))->toThrow(RuntimeException::class);
        expect(f21Read($this->probeRoot, $closed['id']))->toBe($closed);
    }
    expect(count(Http::recorded()))->toBe($sent);
});

test('partial closure permits staged cleanup without losing decisions original evidence or pacing', function () {
    $closed = f21ClosePartial(f21PartialCandidate());
    expect(fn () => app(FileSearchProbe::class)->execute($closed['id'], true, $closed['id'], cleanup: true))->toThrow(RuntimeException::class);
    $paused = f21Read($this->probeRoot, $closed['id']);
    expect($paused['cleanup_requests'])->toBe(30)->and($paused['cleanup_invocations'])->toBe(1)
        ->and($paused['partial_closure'])->toBe($closed['partial_closure']);
    $cleaned = app(FileSearchProbe::class)->execute($closed['id'], true, $closed['id'], cleanup: true);
    expect($cleaned['state'])->toBe('cleaned')->and($cleaned['cleanup_requests'])->toBe(57)
        ->and($cleaned['cleanup_invocations'])->toBe(2)->and($cleaned['generations'])->toBe(11)
        ->and($cleaned['summary'])->toBe($closed['summary'])->and($cleaned['results'])->toBe($closed['results'])
        ->and($cleaned['accepted_failures'])->toBe($closed['accepted_failures'])
        ->and($cleaned['not_executed'])->toBe($closed['not_executed']);
    expect(array_filter($cleaned['interactions'], fn ($record) => ! $record['deleted']))->toBeEmpty()
        ->and(array_filter($cleaned['stores'], fn ($store) => ! $store['deleted']))->toBeEmpty();
    $events = $cleaned['http_events'];
    for ($i = 1; $i < count($events); $i++) {
        expect(strtotime($events[$i]['started_at']) - strtotime($events[$i - 1]['finished_at']))->toBeGreaterThanOrEqual(20);
    }
    $sent = count(Http::recorded());
    expect(f21ClosePartial($cleaned))->toBe($cleaned)
        ->and(app(FileSearchProbe::class)->execute($closed['id']))->toBe($cleaned)
        ->and(app(FileSearchProbe::class)->execute($closed['id'], true, $closed['id'], cleanup: true))->toBe($cleaned)
        ->and(count(Http::recorded()))->toBe($sent);
    expect(fn () => app(FileSearchProbe::class)->execute($closed['id'], true, $closed['id'], step: true))->toThrow(RuntimeException::class);
});

test('partial closure CLI requires its own confirmation and never combines with a remote action', function () {
    $data = f21PartialCandidate();
    $sent = count(Http::recorded());
    $args = ['--run' => $data['id'], '--close-partial' => 'CLOSE-PARTIAL:'.$data['id'],
        '--actor' => 'responsable-F2.1', '--reason' => 'Close the synthetic experiment as partial.'];
    expect(Artisan::call('gemini:file-search-probe', [...$args, '--real' => true]))->toBe(1);
    expect(Artisan::call('gemini:file-search-probe', [...$args, '--close-partial' => 'wrong']))->toBe(1);
    expect(Artisan::call('gemini:file-search-probe', [...$args, '--actor' => '']))->toBe(1);
    expect(Artisan::call('gemini:file-search-probe', $args))->toBe(0);
    expect(count(Http::recorded()))->toBe($sent);
});

test('json encoding failure acceptance rejects conflicting identity error and original request provenance', function (string $invalid) {
    $data = f21PartialCandidate(false);
    if ($invalid === 'id') {
        $data['interactions']['json-encoding']['last_response']['id'] = 'another-id';
    } elseif ($invalid === 'error') {
        $data['interactions']['json-encoding']['last_response']['errors'][0]['code'] = 'OTHER';
    } elseif ($invalid === 'response-store') {
        $data['interactions']['json-encoding']['last_response']['tools'] = [['type' => 'file_search', 'file_search_store_names' => ['fileSearchStores/foreign'], 'top_k' => 3]];
    } elseif ($invalid === 'request-schema') {
        $data['generation_attempts'][10]['request']['response_format']['schema']['additionalProperties'] = true;
        $data['interactions']['json-encoding']['request_sha256'] = hash('sha256', json_encode($data['generation_attempts'][10]['request'], JSON_THROW_ON_ERROR));
    }
    f21Save($this->probeRoot, $data);
    $path = $this->probeRoot.'/'.$data['id'].'/manifest.json';
    $hash = hash_file('sha256', $path);
    $sent = count(Http::recorded());
    expect(fn () => f21AcceptSecondFailure($data))->toThrow(RuntimeException::class);
    expect(hash_file('sha256', $path))->toBe($hash)->and(count(Http::recorded()))->toBe($sent);
})->with(['id', 'error', 'response-store', 'request-schema']);
