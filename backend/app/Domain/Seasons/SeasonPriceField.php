<?php

declare(strict_types=1);

namespace App\Domain\Seasons;

use App\Support\Money;

/** The two amounts customers pay for, each one column of the season. */
enum SeasonPriceField: string
{
    case SellingPrice = 'selling_price_per_kg';
    case SlaughterFee = 'slaughter_fee_per_cow';

    /** A fee of 0 means free slaughtering; a selling price of 0 is a mistake (D-25). */
    public function accepts(Money $value): bool
    {
        return ! $value->isNegative() && ($this === self::SlaughterFee || ! $value->isZero());
    }

    /** Column prefix of who set the value and when, and of the audit action. */
    public function setPrefix(): string
    {
        return match ($this) {
            self::SellingPrice => 'selling_price_set',
            self::SlaughterFee => 'slaughter_fee_set',
        };
    }
}
