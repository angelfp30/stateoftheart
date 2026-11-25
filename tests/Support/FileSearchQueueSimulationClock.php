<?php

namespace Tests\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/** Keep Laravel DatabaseQueue's mutable Carbon clock aligned with the existing seam. */
final class FileSearchQueueSimulationClock extends InventorySimulationClock
{
    public ?\Closure $beforeRead = null;

    public function now(): CarbonImmutable
    {
        if ($this->beforeRead !== null) {
            ($this->beforeRead)();
        }
        $now = parent::now();
        Carbon::setTestNow($now);

        return $now;
    }
}
