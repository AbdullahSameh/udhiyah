<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Farms\FarmInstallment;
use App\Support\Money;

/** A planned payment to a farm and what was paid on it. */
final readonly class InstallmentBalance
{
    public function __construct(public FarmInstallment $installment, public Money $paid) {}

    /** Null when no amount was planned. */
    public function remaining(): ?Money
    {
        return $this->installment->planned_amount?->minus($this->paid)->positivePart();
    }
}
