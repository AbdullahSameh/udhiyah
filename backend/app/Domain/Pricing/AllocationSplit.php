<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

use App\Support\Money;

/**
 * Where a cow's value or its slaughtering fee goes: total = charged + open + rounding.
 * Members never pay for the open part (D-15) or the rounding difference (D-04).
 */
final readonly class AllocationSplit
{
    public function __construct(
        public Money $total,
        /** Sum of the members' rounded parts. */
        public Money $charged,
        /** The part of the places nobody booked. */
        public Money $open,
        public Money $rounding,
    ) {}
}
