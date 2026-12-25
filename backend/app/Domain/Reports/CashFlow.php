<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Support\Money;

/** Money that came in and went out, corrections taken off. It is not profit, and transfers are not part of it. */
final readonly class CashFlow
{
    public function __construct(
        public Money $customerPayments,
        public Money $customerRefunds,
        public Money $farmPayments,
        public Money $slaughtering,
        public Money $otherOutflows,
    ) {}

    public function inflow(): Money
    {
        return $this->customerPayments;
    }

    public function outflow(): Money
    {
        return Money::sum([$this->customerRefunds, $this->farmPayments, $this->slaughtering, $this->otherOutflows]);
    }

    public function net(): Money
    {
        return $this->inflow()->minus($this->outflow());
    }
}
