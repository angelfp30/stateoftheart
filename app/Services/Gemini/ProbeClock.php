<?php

namespace App\Services\Gemini;

use Carbon\CarbonImmutable;

class ProbeClock
{
    public function now(): float
    {
        return microtime(true);
    }

    public function monotonic(): float
    {
        return hrtime(true) / 1000000000;
    }

    public function sleep(float $seconds): void
    {
        usleep((int) ceil(max(0, $seconds) * 1000000));
    }

    public function timestamp(): string
    {
        return CarbonImmutable::createFromTimestampUTC($this->now())->format('Y-m-d\TH:i:s.u\Z');
    }
}
