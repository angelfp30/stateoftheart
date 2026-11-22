<?php

namespace App\Enums;

enum FileSearchDocumentStatus: string
{
    case Pending = 'pending';
    case Uploading = 'uploading';
    case Indexing = 'indexing';
    case Active = 'active';
    case NeedsReview = 'needs_review';
    case Failed = 'failed';
    case DeletePending = 'delete_pending';
    case Deleted = 'deleted';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Pending => in_array($next, [self::Uploading, self::Failed], true),
            self::Uploading => in_array($next, [self::Indexing, self::NeedsReview, self::Failed], true),
            self::Indexing => in_array($next, [self::Active, self::NeedsReview, self::Failed, self::DeletePending], true),
            self::Active => in_array($next, [self::NeedsReview, self::DeletePending], true),
            self::NeedsReview => in_array($next, [self::Indexing, self::Active, self::Failed, self::DeletePending], true),
            self::Failed => in_array($next, [self::NeedsReview, self::DeletePending], true),
            self::DeletePending => in_array($next, [self::Deleted, self::NeedsReview], true),
            self::Deleted => false,
        };
    }
}
