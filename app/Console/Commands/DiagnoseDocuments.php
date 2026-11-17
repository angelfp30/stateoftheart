<?php

namespace App\Console\Commands;

use App\Enums\DocumentStatus;
use App\Enums\ProjectStatus;
use App\Exceptions\ProjectFilesBusy;
use App\Models\Document;
use App\Models\Project;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\ProjectFileLock;
use Illuminate\Console\Command;
use Throwable;

class DiagnoseDocuments extends Command
{
    protected $signature = 'documents:diagnose {--project= : Limit to a project ID}';

    protected $description = 'Read-only verification of private documents, projects and unreferenced resources';

    public function handle(DocumentFiles $files, ProjectFileLock $locks): int
    {
        $project = $this->option('project');
        if ($project !== null && (! ctype_digit((string) $project) || (int) $project < 1
            || (string) (int) $project !== (string) $project)) {
            $this->error('Specify a positive project ID.');

            return self::INVALID;
        }
        $issues = 0;
        $checked = 0;
        $unchecked = 0;
        $inspect = function (int $id) use ($files, $locks, $project, &$issues, &$checked, &$unchecked): void {
            try {
                // Nonblocking: never wait on a writer or claim a busy project was checked.
                $lease = $locks->acquire($id, false);
            } catch (ProjectFilesBusy) {
                $this->line('project='.$id.' issue=project_busy_not_checked');
                $unchecked++;

                return;
            } catch (Throwable) {
                $this->line('project='.$id.' issue=coordination_unavailable_not_checked');
                $unchecked++;

                return;
            }
            try {
                // Buffer findings: a failed scan must not look like a complete inspection.
                $findings = $this->inspectProject($id, $files, $project !== null);
                foreach ($findings as $finding) {
                    $this->line($finding);
                }
                $issues += count($findings);
                $checked++;
            } catch (Throwable) {
                $this->line('project='.$id.' issue=storage_or_database_unavailable_not_checked');
                $unchecked++;
            } finally {
                $lease->release();
            }
        };
        if ($project !== null) {
            $inspect((int) $project);
        } else {
            $seen = [];
            foreach (Project::query()->select('id')->lazyById(100) as $row) {
                $seen[$row->id] = true;
                $inspect($row->id);
            }
            try {
                $files->assertLocation('projects');
                foreach ($files->disk()->directories('projects') as $directory) {
                    $name = basename($directory);
                    if (! ctype_digit($name) || (int) $name < 1 || (string) (int) $name !== $name) {
                        $this->line('issue=unreferenced_directory');
                        $issues++;
                    } elseif (! isset($seen[(int) $name])) {
                        // Includes orphan namespaces and projects created during enumeration.
                        $inspect((int) $name);
                    }
                }
                foreach ($files->disk()->files('projects') as $unused) {
                    $this->line('issue=unreferenced_file');
                    $issues++;
                }
            } catch (Throwable) {
                $this->line('issue=storage_scan_unavailable_not_checked');
                $unchecked++;
            }
        }
        $this->line('Read-only diagnostic completed. Issues: '.$issues.'; projects checked: '.$checked.'; not checked: '.$unchecked);

        return $issues > 0 || $unchecked > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<string> */
    private function inspectProject(int $id, DocumentFiles $files, bool $explicit): array
    {
        $findings = [];
        $project = Project::query()->find($id);
        if ($project !== null && $project->status !== ProjectStatus::Draft) {
            $findings[] = 'project='.$id.' issue='.($project->status === ProjectStatus::Deleting ? 'project_deletion_pending' : 'project_deletion_failed');
        }
        $known = [];
        foreach (Document::query()->where('project_id', $id)->lazyById(100) as $document) {
            $issue = null;
            if (! $files->managed($document)) {
                $issue = 'unmanaged_location';
            } else {
                $known[$document->private_path] = true;
                $known[$files->temporary($document)] = true;
                $exists = $files->finalExists($document);
                if (in_array($document->status, [DocumentStatus::Deleting, DocumentStatus::DeletionFailed], true)) {
                    $issue = $document->status === DocumentStatus::Deleting ? 'deletion_pending' : 'deletion_failed';
                } elseif ($document->status === DocumentStatus::Stored) {
                    $issue = ! $exists ? 'stored_file_missing' : (! $files->matches($document, $document->private_path) ? 'stored_integrity_mismatch' : null);
                    if ($issue === null && $files->disk()->exists($files->temporary($document))) {
                        $issue = 'unexpected_temporary_file';
                    }
                } elseif ($exists) {
                    $issue = 'unconfirmed_final_file';
                } elseif ($document->hasExpiredUploadReservation()) {
                    $issue = 'expired_reservation';
                } elseif ($document->status === DocumentStatus::UploadFailed && $document->error_code !== 'upload_failed_clean') {
                    $issue = 'cleanup_pending';
                } elseif ($files->disk()->exists($files->temporary($document)) && $document->status !== DocumentStatus::Uploading) {
                    $issue = 'unexpected_temporary_file';
                }
            }
            if ($issue !== null) {
                $findings[] = 'document='.$document->id.' issue='.$issue;
            }
        }
        $prefix = 'projects/'.$id;
        $files->assertLocation($prefix);
        foreach ($files->disk()->directories($prefix) as $directory) {
            $files->assertLocation($directory);
            $findings[] = 'project='.$id.' issue=unreferenced_directory';
        }
        foreach ($files->disk()->allFiles($prefix) as $path) {
            if (! isset($known[$path])) {
                // Never print paths, tokens, original names or contents.
                $findings[] = 'project='.$id.' issue=unreferenced_file';
            }
        }

        // F1.6 intentionally leaves empty namespace directories after successful deletion.
        if ($project === null && ($explicit || $findings !== [])) {
            array_unshift($findings, 'project='.$id.' issue=project_missing');
        }

        return $findings;
    }
}
