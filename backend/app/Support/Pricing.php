<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/** Integer-only pricing. Every result is rounded half-up to a whole EGP on its own (D-04, D-05, D-16). */
final class Pricing
{
    /** @param int $units 0 to 420; an unbooked remainder doesn't have to be a valid share */
    public static function cowValueForUnits(WeightKg $weight, Money $pricePerKg, int $units): Money
    {
        self::assertCalculable($pricePerKg, $units);

        // centi-kg × piasters × units, over 100 centi-kg × 420 units × 100 piasters
        return self::wholeEgp($weight->centiKg * $pricePerKg->piasters * $units, 100 * ShareFraction::TOTAL_UNITS * 100);
    }

    /** @param int $units 0 to 420; an unbooked remainder doesn't have to be a valid share */
    public static function feeForUnits(Money $feePerCow, int $units): Money
    {
        self::assertCalculable($feePerCow, $units);

        return self::wholeEgp($feePerCow->piasters * $units, ShareFraction::TOTAL_UNITS * 100);
    }

    public static function shareCharge(WeightKg $weight, Money $pricePerKg, ShareFraction $share): Money
    {
        return self::cowValueForUnits($weight, $pricePerKg, $share->units());
    }

    public static function cowValue(WeightKg $weight, Money $pricePerKg): Money
    {
        return self::cowValueForUnits($weight, $pricePerKg, ShareFraction::TOTAL_UNITS);
    }

    public static function feeShare(Money $feePerCow, ShareFraction $share): Money
    {
        return self::feeForUnits($feePerCow, $share->units());
    }

    /** Half-up: floor(n/d + 1/2). Both divisors above are even, so d/2 is exact. */
    private static function wholeEgp(int $numerator, int $divisor): Money
    {
        return Money::fromPiasters(intdiv($numerator + intdiv($divisor, 2), $divisor) * 100);
    }

    private static function assertCalculable(Money $amount, int $units): void
    {
        if ($amount->isNegative() || $units < 0 || $units > ShareFraction::TOTAL_UNITS) {
            throw new InvalidArgumentException("Cannot price {$units}/420 units at {$amount->piasters} piasters.");
        }
    }
}
