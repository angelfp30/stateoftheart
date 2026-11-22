<?php

namespace App\Enums;

enum FileSearchCleanupStatus: string
{
    case NotRequested = 'not_requested';
    case Pending = 'pending';
    case Running = 'running';
    case NeedsReview = 'needs_review';
    case Completed = 'completed';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::NotRequested => $next === self::Pending,
            self::Pending => in_array($next, [self::Running, self::NeedsReview], true),
            self::Running => in_array($next, [self::Completed, self::NeedsReview], true),
            self::NeedsReview => in_array($next, [self::Pending, self::Running], true),
            self::Completed => false,
        };
    }
}
