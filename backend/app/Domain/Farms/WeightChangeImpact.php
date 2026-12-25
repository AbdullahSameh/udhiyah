<?php

declare(strict_types=1);

namespace App\Domain\Farms;

use App\Domain\Pricing\ChargeResult;
use App\Domain\Pricing\ReservationChargeDelta;

/** What a new weight does to the members of the cow's group and to what the farm is paid for the cow. */
final readonly class WeightChangeImpact
{
    /** @param list<ReservationChargeDelta> $rows by reservation id */
    public function __construct(
        public array $rows,
        public ChargeResult $purchaseBefore,
        public ChargeResult $purchaseAfter,
        /** Null for a removed cow: the farm isn't paid for it. */
        public ?FarmOrderPayableDelta $order,
    ) {}

    /** @return list<ReservationChargeDelta> */
    public function affected(): array
    {
        return array_values(array_filter($this->rows, fn ($row) => $row->isAffected()));
    }

    public function affectedCount(): int
    {
        return count($this->affected());
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'affected' => $this->affectedCount(),
            'rows' => array_map(fn ($row) => $row->toArray(), $this->affected()),
            'purchase_before' => $this->purchaseBefore->toArray(),
            'purchase_after' => $this->purchaseAfter->toArray(),
            'order' => $this->order?->toArray(),
        ];
    }
}
