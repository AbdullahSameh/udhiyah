<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Finance\CustomerSummary;
use App\Domain\Finance\ReservationBalance;

/** What customers owe and paid in a season: every active reservation, and cancelled ones that still have money on them. */
final readonly class CustomerBalancesReport
{
    /** @param list<CustomerCredit> $credits by customer id */
    public function __construct(
        /** The rows and their totals. */
        public CustomerSummary $summary,
        public array $credits,
    ) {}

    /** @return list<ReservationBalance> final amounts only: an unknown amount is no debt of 0 */
    public function owing(): array
    {
        return array_values(array_filter($this->summary->reservations, fn (ReservationBalance $b) => $b->remaining()?->isZero() === false));
    }

    /** The totals of owing() alone. */
    public function owingSummary(): CustomerSummary
    {
        return new CustomerSummary($this->owing(), $this->summary->unallocatedCredit);
    }
}
