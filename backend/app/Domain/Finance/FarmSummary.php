<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Support\Money;

/** One farm in one season. What is owed on one order never hides what was paid too much on another (D-22). */
final readonly class FarmSummary
{
    /** @param list<FarmOrderBalance> $orders by id */
    public function __construct(
        public array $orders,
        /** Paid to the farm but not put on any order. */
        public Money $unallocated,
    ) {}

    /** Over the orders whose amount is final. */
    public function payable(): Money
    {
        return Money::sum(array_filter(array_map(fn (FarmOrderBalance $b) => $b->payable->amount, $this->orders)));
    }

    /** What was put on the orders; unallocated money comes on top. */
    public function paid(): Money
    {
        return Money::sum(array_map(fn (FarmOrderBalance $b) => $b->paid, $this->orders));
    }

    public function remaining(): Money
    {
        return Money::sum(array_filter(array_map(fn (FarmOrderBalance $b) => $b->remaining(), $this->orders)));
    }

    public function overpaid(): Money
    {
        return Money::sum(array_filter(array_map(fn (FarmOrderBalance $b) => $b->overpaid(), $this->orders)));
    }

    /** False when there are only amounts nobody knows yet: a sum of 0 would be wrong then. */
    public function hasFinal(): bool
    {
        return $this->orders === [] || $this->notFinalCount() < count($this->orders);
    }

    public function notFinalCount(): int
    {
        return count(array_filter($this->orders, fn (FarmOrderBalance $b) => ! $b->payable->isFinalized()));
    }
}
