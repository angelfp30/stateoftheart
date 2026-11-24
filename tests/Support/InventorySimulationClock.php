<?php

namespace Tests\Support;

use App\Services\FileSearch\FileSearchDocumentClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;

class InventorySimulationClock extends FileSearchDocumentClock
{
    public float $elapsed = 0;

    public function __construct(public CarbonImmutable $base) {}

    public function now(): CarbonImmutable
    {
        $this->elapsed += 0.000001;
        $now = $this->base->addMicroseconds((int) round($this->elapsed * 1_000_000));
        Date::setTestNow($now);

        return $now;
    }

    public function seconds(): float
    {
        return $this->elapsed;
    }

    public function wait(float $seconds): void
    {
        $this->elapsed += $seconds;
    }
}
