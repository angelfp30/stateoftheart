<?php

namespace App\Console\Commands;

use App\Actions\CreateProject;
use App\Actions\UpdateDocumentBibliography;
use App\Actions\UploadDocument;
use App\Models\User;
use App\Services\Operations\ExperimentalCorpusFiles as Files;
use App\Services\Operations\SupervisedTrialPacket as Packet;
use App\Support\BibliographicMetadata;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

final class ImportExperimentalCorpus extends Command
{
    protected $signature = 'documents:import-corpus {manifest} {--owner=} {--from=}';

    protected $description = 'Import seven private PDFs through normal admission without starting analysis';

    public function handle(): int
    {
        $previous = umask(0077);
        $project = null;
        try {
            Files::guard();
            $owner = User::findOrFail((int) $this->option('owner'));
            $folder = Files::directory((string) $this->option('from'));
            $manifestPath = (string) $this->argument('manifest');
            Files::directory(dirname($manifestPath));
            $manifest = Packet::read($manifestPath);
            Validator::make($manifest, [
                'corpus_id' => ['required', 'string', 'max:100', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_-]*\z/'],
                'title' => ['required', 'string'], 'research_topic' => ['required', 'string', 'regex:/\S/u'],
                'documents' => ['required', 'array', 'list', 'size:7'],
                'documents.*' => ['required', 'array:file,bibliographic_metadata'],
                'documents.*.file' => ['required', 'string', 'distinct'],
                'documents.*.bibliographic_metadata' => ['sometimes', 'nullable', 'array'],
            ])->validate();
            if (array_diff(array_keys($manifest), ['corpus_id', 'title', 'research_topic', 'documents']) !== []) {
                throw new RuntimeException('manifest_shape');
            }
            $inputs = [];
            foreach ($manifest['documents'] as $entry) {
                // Basenames only: no traversal or symlink ancestors under the input folder.
                if ($entry['file'] !== basename(str_replace('\\', '/', $entry['file']))) {
                    throw new RuntimeException('input_path');
                }
                $path = $folder.DIRECTORY_SEPARATOR.$entry['file'];
                if (! is_file($path) || is_link($path) || ! is_readable($path)) {
                    throw new RuntimeException('input_file');
                }
                $inputs[] = ['path' => $path, 'bytes' => filesize($path), 'sha256' => hash_file('sha256', $path),
                    'metadata' => BibliographicMetadata::validate($entry['bibliographic_metadata'] ?? null)];
            }
            if (count(array_unique(array_column($inputs, 'sha256'))) !== 7) {
                throw new RuntimeException('duplicate_originals');
            }
            $parent = storage_path('app/private/corpus-imports');
            if (! is_dir($parent) && ! mkdir($parent, 0700)) {
                throw new RuntimeException('import_directory');
            }
            Files::directory($parent);
            $out = $parent.'/'.hash('sha256', $owner->id.':'.$manifest['corpus_id']);
            if (! @mkdir($out, 0700)) {
                throw new RuntimeException('corpus_already_claimed_review_existing_receipt');
            }
            $identity = ['format' => 'corpus-ingestion-v1', 'corpus_id' => $manifest['corpus_id'], 'owner_id' => $owner->id,
                'manifest_sha256' => hash('sha256', Packet::json($manifest))];
            Files::progress($out, [...$identity, 'state' => 'claimed']);
            $project = app(CreateProject::class)->handle($owner, array_intersect_key($manifest, array_flip(['title', 'research_topic'])));
            Files::progress($out, ['project_id' => $project->id, 'state' => 'project_created']);
            $documents = [];
            foreach ($inputs as $i => $input) {
                $document = app(UploadDocument::class)->handle($owner, $project,
                    new UploadedFile($input['path'], $manifest['documents'][$i]['file'], test: true));
                if ($document->size !== $input['bytes'] || $document->sha256 !== $input['sha256']) {
                    throw new RuntimeException('input_changed');
                }
                app(UpdateDocumentBibliography::class)->handle($owner, $project, $document, $input['metadata']);
                $documents[] = ['position' => $i + 1, 'document_id' => $document->id, 'bytes' => $document->size,
                    'sha256' => $document->sha256, 'bibliographic_metadata' => $document->fresh()->bibliographic_metadata];
                Files::progress($out, ['state' => 'document_stored', ...$documents[$i]]);
            }
            $receipt = [...$identity, 'project_id' => $project->id, 'documents' => $documents, 'corpus_bytes' => array_sum(array_column($documents, 'bytes')), 'state' => 'complete'];
            Packet::exclusive($out.'/ingestion.json', Packet::json($receipt));
            $this->line(Packet::json(['owner_id' => $owner->id, 'project_id' => $project->id,
                'documents' => array_map(fn ($d) => array_diff_key($d, ['bibliographic_metadata' => true]), $documents),
                'ingestion' => $out.'/ingestion.json', 'corpus_bytes' => $receipt['corpus_bytes'], 'analysis_started' => false]));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('corpus_import_blocked; review private progress; project_id='.($project->id ?? 'none'));

            return self::FAILURE;
        } finally {
            umask($previous);
        }
    }
}
