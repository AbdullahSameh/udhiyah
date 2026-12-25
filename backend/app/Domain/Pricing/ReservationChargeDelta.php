<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

use App\Support\Money;

final readonly class ReservationChargeDelta
{
    public function __construct(public int $reservationId, public ReservationCharge $before, public ReservationCharge $after, public Money $netPaid) {}

    /** True when any amount changes, even while the total isn't final. */
    public function isAffected(): bool
    {
        return self::amounts($this->before) !== self::amounts($this->after);
    }

    /** What the customer still owes now, negative when they paid more. Null while the total isn't final. */
    public function balanceBefore(): ?Money
    {
        return $this->before->total()->amount?->minus($this->netPaid);
    }

    public function balanceAfter(): ?Money
    {
        return $this->after->total()->amount?->minus($this->netPaid);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->reservationId,
            'before' => $this->before->toArray(),
            'after' => $this->after->toArray(),
            'net_paid' => $this->netPaid->piasters,
            'balance_before' => $this->balanceBefore()?->piasters,
            'balance_after' => $this->balanceAfter()?->piasters,
        ];
    }

    /** @return list<?int> the total changes only when one of these does */
    private static function amounts(ReservationCharge $charge): array
    {
        return [$charge->cowShare->amount?->piasters, $charge->slaughterFee->amount?->piasters];
    }
}
