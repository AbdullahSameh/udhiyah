<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

final readonly class ReservationChargeDelta
{
    public function __construct(public int $reservationId, public ReservationCharge $before, public ReservationCharge $after) {}

    /** True when any amount changes, even while the total isn't final. */
    public function isAffected(): bool
    {
        return self::amounts($this->before) !== self::amounts($this->after);
    }

    /** @return array{id: int, before: array<string, mixed>, after: array<string, mixed>} */
    public function toArray(): array
    {
        return ['id' => $this->reservationId, 'before' => $this->before->toArray(), 'after' => $this->after->toArray()];
    }

    /** @return list<?int> the total changes only when one of these does */
    private static function amounts(ReservationCharge $charge): array
    {
        return [$charge->cowShare->amount?->piasters, $charge->slaughterFee->amount?->piasters];
    }
}
