<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Farms\Cow;
use App\Domain\Pricing\ChargeResult;
use App\Support\Money;

/** Buying and selling one cow. The slaughtering fee is never part of it. */
final readonly class CowTrade
{
    public function __construct(
        public Cow $cow,
        public CowTradeKind $kind,
        public ChargeResult $selling,
        public ChargeResult $purchase,
        /** Null unless the cow is fully booked and both values are final. */
        public ?Money $margin,
        /** What the members are charged for the cow. Null without a group or while the value isn't final. */
        public ?Money $booked,
        /** The part of the places nobody booked. */
        public ?Money $unsold,
    ) {}
}
