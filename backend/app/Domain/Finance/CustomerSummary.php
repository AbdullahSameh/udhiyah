<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Support\Money;

/** One customer in one season. */
final readonly class CustomerSummary
{
    /** @param list<ReservationBalance> $reservations active and cancelled, by id */
    public function __construct(
        public array $reservations,
        /** Paid but not put on any reservation. */
        public Money $unallocatedCredit,
    ) {}

    /** What the final reservations are charged for their part of a cow. */
    public function cowShare(): Money
    {
        return $this->sum(fn (ReservationBalance $b) => $b->charge->total()->isFinalized() ? $b->charge->cowShare->amount : null);
    }

    public function slaughterFee(): Money
    {
        return $this->sum(fn (ReservationBalance $b) => $b->charge->total()->isFinalized() ? $b->charge->slaughterFee->amount : null);
    }

    public function total(): Money
    {
        return $this->sum(fn (ReservationBalance $b) => $b->charge->total()->amount);
    }

    /** On all of the reservations, also those that aren't final. */
    public function netPaid(): Money
    {
        return $this->sum(fn (ReservationBalance $b) => $b->netPaid);
    }

    public function kept(): Money
    {
        return $this->sum(fn (ReservationBalance $b) => $b->kept);
    }

    /** Over the reservations whose charge is final; notFinalCount() says how many are left out. */
    public function remaining(): Money
    {
        return $this->sum(fn (ReservationBalance $b) => $b->remaining());
    }

    public function overpaid(): Money
    {
        return $this->sum(fn (ReservationBalance $b) => $b->reservation->isActive() ? $b->overpaid() : null);
    }

    public function creditOnCancelled(): Money
    {
        return $this->sum(fn (ReservationBalance $b) => $b->reservation->isActive() ? null : $b->overpaid());
    }

    /** False when there are only amounts nobody knows yet: a sum of 0 would be wrong then. */
    public function hasFinal(): bool
    {
        return $this->reservations === [] || $this->notFinalCount() < count($this->reservations);
    }

    public function notFinalCount(): int
    {
        return count(array_filter($this->reservations, fn (ReservationBalance $b) => $b->balance() === null));
    }

    /** @param callable(ReservationBalance): ?Money $amount */
    private function sum(callable $amount): Money
    {
        return Money::sum(array_filter(array_map($amount, $this->reservations)));
    }
}
