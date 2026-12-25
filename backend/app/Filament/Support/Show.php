<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Domain\Groups\GroupFill;
use App\Domain\Groups\GroupStatus;
use App\Domain\Groups\MemberEndReason;
use App\Domain\Pricing\ChargeResult;
use App\Domain\Pricing\NotFinalizedReason;
use App\Domain\Reservations\ReservationStatus;
use App\Domain\Seasons\SeasonPriceField;
use App\Domain\Seasons\SeasonStatus;
use App\Support\Money;
use App\Support\ShareFraction;
use App\Support\WeightKg;
use Carbon\CarbonInterface;

/** How the panel writes values. An unknown amount is always said in words, never shown as 0. */
final class Show
{
    public static function money(?Money $amount): string
    {
        if ($amount === null) {
            return __('Not set yet');
        }

        // The mark keeps the minus sign on the left of the number in Arabic text.
        return __(':amount EGP', ['amount' => ($amount->isNegative() ? "\u{200E}" : '').$amount->format()]);
    }

    /** A fee of 0 is a decision, not a missing value (D-25). */
    public static function fee(?Money $fee): string
    {
        return match (true) {
            $fee === null => __('Fee not set yet'),
            $fee->isZero() => __('0 (free)'),
            default => self::money($fee),
        };
    }

    public static function seasonPrice(SeasonPriceField $field, ?Money $value): string
    {
        return $field === SeasonPriceField::SlaughterFee ? self::fee($value) : self::money($value);
    }

    public static function seasonPriceField(SeasonPriceField $field): string
    {
        return match ($field) {
            SeasonPriceField::SellingPrice => __('Selling price per kg'),
            SeasonPriceField::SlaughterFee => __('Slaughtering fee per cow'),
        };
    }

    /** The amount, or "not final" with every reason. */
    public static function charge(ChargeResult $result): string
    {
        return $result->amount !== null
            ? self::money($result->amount)
            : __('Not final').' — '.implode(__(', '), array_map(self::reason(...), $result->reasons));
    }

    /** Without the reasons, for tables and comparisons. */
    public static function shortCharge(ChargeResult $result): string
    {
        return $result->amount !== null ? self::money($result->amount) : __('Not final');
    }

    public static function reason(NotFinalizedReason $reason): string
    {
        return match ($reason) {
            NotFinalizedReason::NotInGroup => __('Not in a group yet'),
            NotFinalizedReason::GroupHasNoCow => __('The group has no cow yet'),
            NotFinalizedReason::CowsMissing => __('Not all agreed cows are registered yet'),
            NotFinalizedReason::CowNotWeighed => __('Not weighed yet'),
            NotFinalizedReason::SellingPriceNotSet => __('Selling price not set yet'),
            NotFinalizedReason::SlaughterFeeNotSet => __('Slaughtering fee not set yet'),
            NotFinalizedReason::PurchasePriceNotSet => __('Farm price not set yet'),
        };
    }

    public static function weight(?WeightKg $weight): string
    {
        return $weight === null ? __('Not weighed yet') : __(':weight kg', ['weight' => $weight->toDecimalString()]);
    }

    public static function share(ShareFraction $share): string
    {
        return $share->units() === ShareFraction::TOTAL_UNITS ? __('Whole cow') : (string) $share;
    }

    /** A part of a cow that doesn't have to be a valid share, such as what is left in a group. */
    public static function units(int $units): string
    {
        if ($units === 0 || $units === ShareFraction::TOTAL_UNITS) {
            return $units === 0 ? __('Nothing') : __('Whole cow');
        }

        [$a, $b] = [$units, ShareFraction::TOTAL_UNITS];

        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return intdiv($units, $a).'/'.intdiv(ShareFraction::TOTAL_UNITS, $a);
    }

    public static function seasonStatus(SeasonStatus $status): string
    {
        return match ($status) {
            SeasonStatus::Open => __('Open'),
            SeasonStatus::Closed => __('Closed'),
        };
    }

    public static function groupStatus(GroupStatus $status): string
    {
        return match ($status) {
            GroupStatus::Open => __('Open group'),
            GroupStatus::Closed => __('Closed group'),
        };
    }

    public static function groupFill(GroupFill $fill): string
    {
        return match ($fill) {
            GroupFill::Empty => __('Empty'),
            GroupFill::Partial => __('Has room'),
            GroupFill::Full => __('Full'),
        };
    }

    public static function reservationStatus(ReservationStatus $status): string
    {
        return match ($status) {
            ReservationStatus::Active => __('Active'),
            ReservationStatus::Cancelled => __('Cancelled'),
        };
    }

    public static function memberEndReason(?MemberEndReason $reason): string
    {
        return match ($reason) {
            null => __('In the group'),
            MemberEndReason::Released => __('Removed'),
            MemberEndReason::Moved => __('Moved to another group'),
            MemberEndReason::ShareChanged => __('Share changed'),
            MemberEndReason::Cancelled => __('Reservation cancelled'),
        };
    }

    public static function dateTime(?CarbonInterface $at): ?string
    {
        return $at?->toImmutable()->setTimezone(config('app.display_timezone'))->format('Y-m-d H:i');
    }

    /** Keeps the direction of every part to itself: without this, "COW-0001 · 450.00 kg" gets mixed up in Arabic. */
    public static function join(?string ...$parts): string
    {
        return implode(' · ', array_map(fn (string $part) => "\u{2068}{$part}\u{2069}", array_filter($parts, filled(...))));
    }

    /** In words: "3 / 7" reads as "7 / 3" in Arabic. */
    public static function outOf(int $count, int $max): string
    {
        return __(':count of :max', ['count' => $count, 'max' => $max]);
    }

    /** In words: an arrow would point the wrong way in Arabic. */
    public static function change(string $before, string $after): string
    {
        return __('from :before to :after', ['before' => $before, 'after' => $after]);
    }
}
