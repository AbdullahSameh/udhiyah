<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Farms\FarmOrder;
use App\Domain\Pricing\ChargeResult;
use App\Support\Money;

/** What a farm gets for one order and what it was paid. Money paid too much is only shown, never booked (D-22). */
final readonly class FarmOrderBalance
{
    public function __construct(public FarmOrder $order, public ChargeResult $payable, public Money $paid) {}

    /** Positive while the farm has money to get, negative when it got more. Null until the payable is final. */
    public function balance(): ?Money
    {
        return $this->payable->amount?->minus($this->paid);
    }

    public function remaining(): ?Money
    {
        return $this->balance()?->positivePart();
    }

    public function overpaid(): ?Money
    {
        return $this->balance()?->negated()->positivePart();
    }

    /** What someone most likely wants to move: what was paid too much, or else all there is. */
    public function movable(): Money
    {
        return $this->overpaid()?->isZero() === false ? $this->overpaid() : $this->paid;
    }
}
