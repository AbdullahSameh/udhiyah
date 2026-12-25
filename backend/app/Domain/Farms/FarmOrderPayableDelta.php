<?php

declare(strict_types=1);

namespace App\Domain\Farms;

use App\Domain\Pricing\ChargeResult;
use App\Support\Money;

final readonly class FarmOrderPayableDelta
{
    public function __construct(
        public int $farmOrderId,
        public ChargeResult $payableBefore,
        public ChargeResult $payableAfter,
        /** Value of the cows weighed so far, so an order that isn't final yet still shows an effect. Null without a price. */
        public ?Money $weighedBefore,
        public ?Money $weighedAfter,
    ) {}

    public function isAffected(): bool
    {
        return $this->payableBefore->amount?->piasters !== $this->payableAfter->amount?->piasters
            || $this->weighedBefore?->piasters !== $this->weighedAfter?->piasters;
    }

    /** @return array{id: int, before: array<string, mixed>, after: array<string, mixed>} */
    public function toArray(): array
    {
        return [
            'id' => $this->farmOrderId,
            'before' => ['payable' => $this->payableBefore->toArray(), 'weighed' => $this->weighedBefore?->piasters],
            'after' => ['payable' => $this->payableAfter->toArray(), 'weighed' => $this->weighedAfter?->piasters],
        ];
    }
}
