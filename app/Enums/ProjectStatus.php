<?php

namespace App\Enums;

enum ProjectStatus: string
{
    case Draft = 'draft';
    case Deleting = 'deleting';
    case DeletionFailed = 'deletion_failed';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Draft => $next === self::Deleting,
            self::Deleting => $next === self::DeletionFailed,
            self::DeletionFailed => $next === self::Deleting,
        };
    }
}
