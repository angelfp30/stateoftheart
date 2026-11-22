<?php

namespace App\Enums;

enum FileSearchOperationState: string
{
    case Prepared = 'prepared';
    case Dispatched = 'dispatched';
    case AwaitingRemote = 'awaiting_remote';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
    case Uncertain = 'uncertain';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Prepared => in_array($next, [self::Dispatched, self::Rejected], true),
            self::Dispatched => in_array($next, [self::AwaitingRemote, self::Confirmed, self::Rejected, self::Uncertain], true),
            self::AwaitingRemote => in_array($next, [self::Confirmed, self::Rejected, self::Uncertain], true),
            self::Uncertain => in_array($next, [self::AwaitingRemote, self::Confirmed, self::Rejected], true),
            self::Confirmed, self::Rejected => false,
        };
    }
}
