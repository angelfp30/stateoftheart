<?php

namespace App\Console\Commands;

use App\Enums\DocumentStatus;
use App\Models\Document;
use App\Services\Documents\DocumentFiles;
use Illuminate\Console\Command;
use Throwable;

class DiagnoseDocuments extends Command
{
    protected $signature = 'documents:diagnose {--project= : Limit to a project ID}';

    protected $description = 'Read-only verification of private documents, reservations and unreferenced files';

    public function handle(DocumentFiles $files): int
    {
        $project = $this->option('project');
        if ($project !== null && (! ctype_digit((string) $project) || (int) $project < 1)) {
            $this->error('Specify a positive project ID.');

            return self::INVALID;
        }
        $query = Document::query()->when($project !== null, fn ($query) => $query->where('project_id', (int) $project));
        $issues = 0;
        $known = [];
        foreach ($query->lazyById(100) as $document) {
            $issue = null;
            try {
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
            } catch (Throwable) {
                $issue = 'storage_unavailable';
            }
            if ($issue !== null) {
                $this->line('document='.$document->id.' issue='.$issue);
                $issues++;
            }
        }
        try {
            $prefix = $project !== null ? 'projects/'.(int) $project : 'projects';
            foreach ($files->disk()->allFiles($prefix) as $path) {
                if (! isset($known[$path])) {
                    // Never print tokens, paths or original filenames.
                    $this->line('issue=unreferenced_file');
                    $issues++;
                }
            }
        } catch (Throwable) {
            $this->line('issue=storage_scan_unavailable');
            $issues++;
        }
        $this->line('Read-only diagnostic completed. Issues: '.$issues);

        return $issues > 0 ? self::FAILURE : self::SUCCESS;
    }
}
