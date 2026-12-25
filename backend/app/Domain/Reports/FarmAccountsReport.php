<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Finance\InstallmentBalance;
use App\Support\Money;

/** What farms get and were paid. Each total stands alone: what was paid too much never lowers what is owed (D-22). */
final readonly class FarmAccountsReport
{
    /**
     * @param  list<FarmAccount>  $farms  by name
     * @param  list<InstallmentBalance>  $upcoming  by due date, those without a date last
     */
    public function __construct(public array $farms, public array $upcoming) {}

    /** Over the orders whose amount is final; notFinalCount() says how many are left out. */
    public function payable(): Money
    {
        return Money::sum(array_map(fn (FarmAccount $f) => $f->summary->payable(), $this->farms));
    }

    public function paid(): Money
    {
        return Money::sum(array_map(fn (FarmAccount $f) => $f->summary->paid(), $this->farms));
    }

    public function remaining(): Money
    {
        return Money::sum(array_map(fn (FarmAccount $f) => $f->summary->remaining(), $this->farms));
    }

    public function overpaid(): Money
    {
        return Money::sum(array_map(fn (FarmAccount $f) => $f->summary->overpaid(), $this->farms));
    }

    public function unallocated(): Money
    {
        return Money::sum(array_map(fn (FarmAccount $f) => $f->summary->unallocated, $this->farms));
    }

    public function hasFinal(): bool
    {
        return $this->farms === [] || array_any($this->farms, fn (FarmAccount $f) => $f->summary->hasFinal());
    }

    public function notFinalCount(): int
    {
        return array_sum(array_map(fn (FarmAccount $f) => $f->summary->notFinalCount(), $this->farms));
    }
}
