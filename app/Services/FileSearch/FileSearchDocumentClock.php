<?php

namespace App\Services\FileSearch;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Local timing seam for testing C4 without real sleeps; never serialized into jobs. */
class FileSearchDocumentClock
{
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::parse(DB::selectOne('select clock_timestamp() as instant')->instant);
    }

    public function seconds(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    public function wait(float $seconds): void
    {
        if ($seconds > 0 && $seconds <= (FileSearchTrial::requested() ? 20 : 1)) {
            usleep((int) ceil($seconds * 1_000_000));
        }
    }
}
