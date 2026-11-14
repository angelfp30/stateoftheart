<?php

namespace App\Enums;

enum DocumentStatus: string
{
    case Uploading = 'uploading';
    case Stored = 'stored';
    case UploadFailed = 'upload_failed';
    case Deleting = 'deleting';
    case DeletionFailed = 'deletion_failed';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Uploading => in_array($next, [self::Stored, self::UploadFailed, self::Deleting], true),
            self::UploadFailed => in_array($next, [self::Uploading, self::Deleting], true),
            self::Stored => $next === self::Deleting,
            self::Deleting => $next === self::DeletionFailed,
            self::DeletionFailed => $next === self::Deleting,
        };
    }
}
