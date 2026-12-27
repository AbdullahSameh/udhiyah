<?php

declare(strict_types=1);

use App\Monitoring\DiskSpace;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;

/** The development Horizon uses the same Redis, so tests never ask the real one. */
function fakeWorkers(bool $areRunning = true): void
{
    $repository = Mockery::mock(MasterSupervisorRepository::class);
    $repository->shouldReceive('all')->andReturn($areRunning ? [(object) ['status' => 'running']] : []);
    app()->instance(MasterSupervisorRepository::class, $repository);
}

function fakeDisk(int $freeGb, int $totalGb = 100): void
{
    app()->instance(DiskSpace::class, new class($freeGb, $totalGb) extends DiskSpace
    {
        public function __construct(private readonly int $free, private readonly int $total) {}

        public function free(): int
        {
            return $this->free * 1024 ** 3;
        }

        public function total(): int
        {
            return $this->total * 1024 ** 3;
        }
    });
}
