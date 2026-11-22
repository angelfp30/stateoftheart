<?php

namespace App\Enums;

enum AnalysisRunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Interrupted = 'interrupted';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Queued => in_array($next, [self::Running, self::Failed, self::Cancelled], true),
            self::Running => in_array($next, [self::Interrupted, self::Completed, self::Failed, self::Cancelled], true),
            self::Interrupted => in_array($next, [self::Running, self::Failed, self::Cancelled], true),
            self::Completed, self::Failed, self::Cancelled => false,
        };
    }
}
