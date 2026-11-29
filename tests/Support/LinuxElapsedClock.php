<?php

namespace Tests\Support;

use App\Services\FileSearch\FileSearchDocumentClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;

/** Initial fixture offset only; every elapsed second is a real monotonic second. */
final class LinuxElapsedClock extends FileSearchDocumentClock
{
    public function __construct(private CarbonImmutable $base, private float $origin)
    {
        Date::setTestNow(fn () => $this->now());
        Carbon::setTestNow(fn () => $this->now());
    }

    public function now(): CarbonImmutable
    {
        return $this->base->addMicroseconds((int) floor(($this->seconds() - $this->origin) * 1000000));
    }
}
