<?php

declare(strict_types=1);

namespace App\Domain\Farms;

/** Removed cows don't count, so remaining = agreed − registered. */
final readonly class FarmOrderCounts
{
    public function __construct(public int $agreed, public int $registered, public int $remaining) {}
}
