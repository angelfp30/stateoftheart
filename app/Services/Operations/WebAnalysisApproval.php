<?php

namespace App\Services\Operations;

use App\Models\AnalysisRun;
use App\Models\Project;
use App\Services\Analysis\AnalysisConfiguration;
use App\Services\FileSearch\FileSearchTrialAuthorization;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/** Read-only approval projection. Never attaches a trial, opens a ledger or enables transport. */
final class WebAnalysisApproval
{
    private const ROOT = '/etc/stateoftheart/file-search-trial';

    private function __construct(private ?string $fixtureDirectory = null, private ?string $fixturePin = null) {}

    public static function installed(): self
    {
        return new self;
    }

    public static function forTesting(string $directory, string $pin): self
    {
        if (! app()->environment('testing') || ! Http::preventingStrayRequests()
            || Http::createPendingRequest()->isAllowedRequestUrl('https://generativelanguage.googleapis.com/v1beta/fileSearchStores')) {
            throw new RuntimeException('web_approval_fixture_forbidden');
        }

        return new self($directory, $pin);
    }

    /** @return array{run:AnalysisRun,hash:string,manifest:array<string,mixed>} */
    public function read(): array
    {
        if ($this->fixtureDirectory === null) {
            $ledger = self::ROOT.'/state.jsonl';
            clearstatcache(true, $ledger);
            self::assertJournalIsolation(PHP_SAPI, is_readable($ledger), is_writable($ledger));
        }
        $packet = json_decode($this->bytes('packet.json'), true, 64, JSON_THROW_ON_ERROR);
        $envelopeBytes = $this->bytes('approved.json');
        $envelope = json_decode($envelopeBytes, true, 32, JSON_THROW_ON_ERROR);
        $key = $this->bytes('authority.pub');
        $hash = hash('sha256', $envelopeBytes);
        $optIn = json_decode($this->bytes('web-start.json'), true, 16, JSON_THROW_ON_ERROR);
        $fixture = $this->fixtureDirectory !== null;
        $summary = SupervisedTrialPacket::verify($packet, $envelope, $key,
            $fixture ? $this->fixturePin : FileSearchTrialAuthorization::authoritySha256());
        if ((! $fixture && ($envelope['purpose'] !== 'file-search-live-v1' || ! FileSearchTrialAuthorization::operationallyApproved()))
            || trim($this->bytes('approved.sha256')) !== $hash
            || $optIn !== ['version' => 1, 'enabled' => true, 'release_sha' => $packet['release_sha'],
                'run_id' => $summary['run'], 'authorization_sha256' => $hash]
            || (! $fixture && realpath(base_path()) !== '/var/www/stateoftheart/releases/'.$packet['release_sha'])) {
            throw new RuntimeException('web_approval_closed');
        }
        $m = $packet['manifest'];
        $run = AnalysisRun::query()->with('project', 'runDocuments.document')->whereKey($m['run_id'])->firstOrFail();
        $documents = $run->runDocuments->map(fn ($d) => $d->only(['id', 'document_id', 'position', 'size_snapshot', 'sha256_snapshot']))->all();
        if ($run->project_id !== $m['project_id'] || $run->project->user_id !== $m['owner_id']
            || $run->input_fingerprint !== $m['input_fingerprint'] || $run->topic_snapshot !== $packet['input']['topic']
            || AnalysisConfiguration::validate($run->configuration_snapshot) !== $packet['input']['configuration'] || $documents !== $m['documents']
            || $run->created_at->utc()->format('Y-m-d\TH:i:s.u\Z') !== $packet['created_at']) {
            throw new RuntimeException('web_approval_identity');
        }

        return ['run' => $run, 'hash' => $hash, 'manifest' => $m];
    }

    /** @return array{id:int,document_ids:list<int>}|null */
    public function available(Project $project): ?array
    {
        try {
            $approval = $this->read();
            $run = $approval['run'];
            if (time() >= (new \DateTimeImmutable($approval['manifest']['issued_at']))->getTimestamp() + $approval['manifest']['windows']['preparation']
                || $run->project_id !== $project->id || $run->status->value !== 'queued'
                || $run->getAttribute('web_requested_at') !== null || $run->fileSearch !== null) {
                return null;
            }

            return ['id' => $run->id, 'document_ids' => array_column($approval['manifest']['documents'], 'document_id')];
        } catch (Throwable) {
            return null;
        }
    }

    // This reader also runs as the CLI worker, which legitimately needs the ledger.
    // Web processes must fail closed if the runtime group still grants ledger access.
    private static function assertJournalIsolation(string $sapi, bool $readable, bool $writable): void
    {
        if ($sapi !== 'cli' && ($readable || $writable)) {
            throw new RuntimeException('web_journal_exposed');
        }
    }

    private function bytes(string $name): string
    {
        $root = $this->fixtureDirectory ?? self::ROOT;
        $path = $root.'/'.$name;
        if ($this->fixtureDirectory === null) {
            foreach (['/etc', '/etc/stateoftheart', $root, $path] as $part) {
                clearstatcache(true, $part);
                $stat = @lstat($part);
                if ($stat === false || $stat['uid'] !== 0 || ($stat['mode'] & 0022) !== 0
                    || is_link($part) || realpath($part) !== $part || is_writable($part)) {
                    throw new RuntimeException('web_approval_protection');
                }
            }
            if ((fileperms($path) & 0007) !== 0) {
                throw new RuntimeException('web_approval_protection');
            }
        }
        if (! is_file($path) || is_link($path) || filesize($path) > 262144) {
            throw new RuntimeException('web_approval_file');
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException('web_approval_file');
        }

        return $bytes;
    }
}
