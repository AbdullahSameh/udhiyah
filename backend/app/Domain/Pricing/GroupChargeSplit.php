<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

final readonly class GroupChargeSplit
{
    public function __construct(
        /** Null until the group's cow is weighed and the selling price is set. */
        public ?AllocationSplit $cow,
        /** Null until the slaughtering fee is set. */
        public ?AllocationSplit $fee,
    ) {}
}
