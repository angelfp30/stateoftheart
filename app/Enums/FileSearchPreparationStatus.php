<?php

namespace App\Enums;

enum FileSearchPreparationStatus: string
{
    case Pending = 'pending';
    case Preparing = 'preparing';
    case Indexing = 'indexing';
    case Ready = 'ready';
    case Paused = 'paused';
    case NeedsReview = 'needs_review';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Pending => in_array($next, [self::Preparing, self::Failed, self::Cancelled], true),
            self::Preparing => in_array($next, [self::Indexing, self::Paused, self::NeedsReview, self::Failed, self::Cancelled], true),
            self::Indexing => in_array($next, [self::Ready, self::Paused, self::NeedsReview, self::Failed, self::Cancelled], true),
            self::Paused, self::NeedsReview => in_array($next, [self::Preparing, self::Indexing, self::Failed, self::Cancelled], true),
            self::Ready => in_array($next, [self::NeedsReview, self::Cancelled], true),
            self::Failed, self::Cancelled => false,
        };
    }
}
