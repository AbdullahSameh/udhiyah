<?php

declare(strict_types=1);

namespace App\Domain\Groups;

final readonly class GroupState
{
    public function __construct(
        public int $participants,
        public int $allocatedUnits,
        public int $availableUnits,
        public GroupFill $fill,
        public bool $hasCow,
        public GroupStatus $status,
    ) {}
}
