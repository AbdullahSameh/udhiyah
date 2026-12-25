<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

use App\Domain\Farms\Cow;
use App\Domain\Farms\FarmOrder;
use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupMember;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\SeasonPriceField;
use App\Support\Money;
use App\Support\Pricing;
use App\Support\ShareFraction;
use App\Support\WeightKg;
use Closure;

/** Every amount is worked out from the current share, weight, prices and fee; none is stored (D-06). It never writes. */
final class ChargeCalculator
{
    /** Load these before calculating many reservations at once. */
    public const array RESERVATION_RELATIONS = ['season', 'activeMembership.group.activeCow'];

    /** A cancelled reservation owes nothing (A-12). */
    public function reservationCharge(Reservation $reservation, ?PricingOverrides $overrides = null): ReservationCharge
    {
        if (! $reservation->isActive()) {
            return new ReservationCharge(ChargeResult::finalized(Money::zero()), ChargeResult::finalized(Money::zero()));
        }

        $overrides ??= PricingOverrides::none();
        $fee = $overrides->seasonPrice($reservation->season, SeasonPriceField::SlaughterFee);

        return new ReservationCharge(
            $this->cowShare($reservation, $overrides),
            $fee === null
                ? ChargeResult::notFinalized(NotFinalizedReason::SlaughterFeeNotSet)
                : ChargeResult::finalized(Pricing::feeShare($fee, $reservation->share())),
        );
    }

    public function cowSellingValue(Cow $cow, ?PricingOverrides $overrides = null): ChargeResult
    {
        $overrides ??= PricingOverrides::none();

        return $this->cowValue(
            $overrides->weight($cow),
            $overrides->seasonPrice($cow->season, SeasonPriceField::SellingPrice),
            NotFinalizedReason::SellingPriceNotSet,
        );
    }

    public function cowPurchaseValue(Cow $cow, ?PricingOverrides $overrides = null): ChargeResult
    {
        $overrides ??= PricingOverrides::none();

        return $this->cowValue(
            $overrides->weight($cow),
            $overrides->purchasePrice($cow->season_id, $cow->farm_id),
            NotFinalizedReason::PurchasePriceNotSet,
        );
    }

    /** Final when the farm's price is set and every agreed cow is registered and weighed. A called-off order owes 0 (D-28). */
    public function farmOrderPayable(FarmOrder $order, ?PricingOverrides $overrides = null): ChargeResult
    {
        if ($order->agreed_count === 0) {
            return ChargeResult::finalized(Money::zero());
        }

        $overrides ??= PricingOverrides::none();
        $weights = $this->weights($order, $overrides);
        $price = $overrides->purchasePrice($order->season_id, $order->farm_id);
        $reasons = array_keys(array_filter([
            NotFinalizedReason::CowsMissing->value => count($weights) < $order->agreed_count,
            NotFinalizedReason::CowNotWeighed->value => in_array(null, $weights, true),
            NotFinalizedReason::PurchasePriceNotSet->value => $price === null,
        ]));

        return $reasons === [] && $price !== null
            ? ChargeResult::finalized($this->sumOfCows($weights, $price))
            : ChargeResult::notFinalized(...array_map(NotFinalizedReason::from(...), $reasons));
    }

    /** What the cows weighed so far cost, or null while the farm's price isn't set. */
    public function farmOrderWeighedValue(FarmOrder $order, ?PricingOverrides $overrides = null): ?Money
    {
        $overrides ??= PricingOverrides::none();
        $price = $overrides->purchasePrice($order->season_id, $order->farm_id);

        return $price === null ? null : $this->sumOfCows($this->weights($order, $overrides), $price);
    }

    public function groupSplit(CowGroup $group): GroupChargeSplit
    {
        $units = array_values($group->activeMembers->map(fn (GroupMember $member) => $member->share_units)->all());
        $weight = $group->activeCow?->weight_kg;
        $price = $group->season->selling_price_per_kg;
        $fee = $group->season->slaughter_fee_per_cow;

        return new GroupChargeSplit(
            cow: $weight === null || $price === null ? null : $this->split($units, fn (int $u) => Pricing::cowValueForUnits($weight, $price, $u)),
            fee: $fee === null ? null : $this->split($units, fn (int $u) => Pricing::feeForUnits($fee, $u)),
        );
    }

    private function cowShare(Reservation $reservation, PricingOverrides $overrides): ChargeResult
    {
        $group = $reservation->activeMembership?->group;
        $cow = $group?->activeCow;
        $weight = $cow === null ? null : $overrides->weight($cow);
        $price = $overrides->seasonPrice($reservation->season, SeasonPriceField::SellingPrice);

        if ($weight !== null && $price !== null) {
            return ChargeResult::finalized(Pricing::shareCharge($weight, $price, $reservation->share()));
        }

        return ChargeResult::notFinalized(...array_filter([
            match (true) {
                $group === null => NotFinalizedReason::NotInGroup,
                $cow === null => NotFinalizedReason::GroupHasNoCow,
                $weight === null => NotFinalizedReason::CowNotWeighed,
                default => null,
            },
            $price === null ? NotFinalizedReason::SellingPriceNotSet : null,
        ]));
    }

    private function cowValue(?WeightKg $weight, ?Money $price, NotFinalizedReason $noPrice): ChargeResult
    {
        return $weight !== null && $price !== null
            ? ChargeResult::finalized(Pricing::cowValue($weight, $price))
            : ChargeResult::notFinalized(...array_filter([
                $weight === null ? NotFinalizedReason::CowNotWeighed : null,
                $price === null ? $noPrice : null,
            ]));
    }

    /** @return list<?WeightKg> one per registered cow */
    private function weights(FarmOrder $order, PricingOverrides $overrides): array
    {
        return array_values($order->registeredCows->map(fn (Cow $cow) => $overrides->weight($cow))->all());
    }

    /** @param list<?WeightKg> $weights each cow is rounded on its own (D-05); an unweighed one adds nothing */
    private function sumOfCows(array $weights, Money $price): Money
    {
        return array_reduce(
            $weights,
            fn (Money $sum, ?WeightKg $weight) => $weight === null ? $sum : $sum->plus(Pricing::cowValue($weight, $price)),
            Money::zero(),
        );
    }

    /**
     * @param  list<int>  $units  booked by each member
     * @param  Closure(int): Money  $priceOf
     */
    private function split(array $units, Closure $priceOf): AllocationSplit
    {
        $total = $priceOf(ShareFraction::TOTAL_UNITS);
        $charged = array_reduce($units, fn (Money $sum, int $u) => $sum->plus($priceOf($u)), Money::zero());
        $open = $priceOf(ShareFraction::TOTAL_UNITS - array_sum($units));

        return new AllocationSplit($total, $charged, $open, $total->minus($charged)->minus($open));
    }
}
