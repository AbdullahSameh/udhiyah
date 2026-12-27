<?php

declare(strict_types=1);

namespace App\Monitoring;

final readonly class HealthReport
{
    /**
     * @param  string  $status  ok, degraded or down
     * @param  array<string, string>  $checks  ok, down, stale or unknown, by what was checked
     */
    public function __construct(public string $status, public array $checks) {}

    public function isDown(): bool
    {
        return $this->status === 'down';
    }
}
