<?php

namespace App\Services\Operations;

use RuntimeException;

/** Protocol only. The actual clock and kill belong to systemd, never a PHP timer. */
final class WorkerDeadline
{
    private string $phase = 'new';

    private ?string $job = null;

    public function start(): void
    {
        $this->require('new');
        $this->phase = 'idle';
    }

    public function popping(): void
    {
        $this->require('idle');
        $this->phase = 'reserving';
    }

    public function popped(?string $job): void
    {
        $this->require('reserving');
        $this->job = $job;
        $this->phase = $job === null ? 'idle' : 'reserved';
    }

    public function processing(string $job): void
    {
        $this->require('reserved');
        if ($job !== $this->job) {
            throw new RuntimeException('worker_boundary_job_identity');
        }
        $this->phase = 'executing';
    }

    public function finished(string $job): void
    {
        $this->require('executing');
        if ($job !== $this->job) {
            throw new RuntimeException('worker_boundary_job_identity');
        }
        $this->phase = 'idle';
        $this->job = null;
    }

    private function require(string $phase): void
    {
        if ($this->phase !== $phase) {
            throw new RuntimeException('worker_boundary_protocol');
        }
    }
}
