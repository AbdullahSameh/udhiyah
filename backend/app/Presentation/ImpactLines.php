<?php

declare(strict_types=1);

namespace App\Presentation;

use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmOrderPayableDelta;
use App\Domain\Farms\FarmPriceChangeImpact;
use App\Domain\Farms\WeightChangeImpact;
use App\Domain\Pricing\ChargeResult;
use App\Domain\Pricing\ReservationChargeDelta;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\PriceChangeImpact;
use App\Domain\Seasons\SeasonReview;
use App\Support\Money;

/** One line per reservation or order whose amount changes. */
final class ImpactLines
{
    /** @return list<string> */
    public static function season(PriceChangeImpact $impact): array
    {
        return self::reservations($impact->affected());
    }

    /** @return list<string> */
    public static function weight(WeightChangeImpact $impact): array
    {
        $lines = self::reservations($impact->affected());

        if ($impact->purchaseBefore->amount?->piasters !== $impact->purchaseAfter->amount?->piasters) {
            $lines[] = __('Paid to the farm for this cow: :change', ['change' => self::change($impact->purchaseBefore, $impact->purchaseAfter)]);
        }

        if ($impact->order?->isAffected() === true) {
            array_push($lines, ...self::orders([$impact->order]));
        }

        return $lines;
    }

    /** @return list<string> */
    public static function farm(FarmPriceChangeImpact $impact): array
    {
        return self::orders($impact->affected());
    }

    /** @return list<string> what is still open in a season, only the points there are */
    public static function review(SeasonReview $review): array
    {
        $amount = fn (string $label, Money $amount): ?string => $amount->isZero() ? null : strtr($label, [':amount' => Show::money($amount)]);
        $count = fn (string $label, int $count): ?string => $count === 0 ? null : strtr($label, [':count' => (string) $count]);

        return array_values(array_filter([
            $review->sellingPriceMissing ? __('Selling price not set yet') : null,
            $review->slaughterFeeMissing ? __('Slaughtering fee not set yet') : null,
            $count(__('Farms without a price: :count'), $review->farmPricesMissing),
            $count(__('Reservations without a final amount: :count'), $review->reservationsNotFinal),
            $count(__('Farm orders without a final amount: :count'), $review->ordersNotFinal),
            $amount(strtr(__('Customers still owe: :amount (customers: :count)'), [':count' => (string) $review->customersOwing]), $review->customerRemaining),
            $amount(__('Customers paid too much: :amount'), $review->customerOverpaid),
            $amount(__('Credit of customers: :amount'), $review->customerCredit),
            $amount(__('Still to pay to farms: :amount'), $review->farmRemaining),
            $amount(__('Paid too much to farms: :amount'), $review->farmOverpaid),
            $amount(__('Paid to farms without an order: :amount'), $review->farmUnallocated),
            $count(__('Unfinished operations that were not saved: :count'), $review->unfinishedDrafts),
        ]));
    }

    /**
     * @param  list<FarmOrderPayableDelta>  $rows
     * @return list<string>
     */
    private static function orders(array $rows): array
    {
        $orders = FarmOrder::query()->findMany(array_map(fn ($row) => $row->farmOrderId, $rows))->keyBy('id');

        return array_map(function ($row) use ($orders): string {
            $isFinal = $row->payableBefore->isFinalized() || $row->payableAfter->isFinalized();

            return strtr($isFinal ? __(':order: total :change') : __(':order: weighed cows :change'), [
                ':order' => $orders->get($row->farmOrderId)->reference ?? '',
                ':change' => $isFinal
                    ? self::change($row->payableBefore, $row->payableAfter)
                    : Show::change(Show::money($row->weighedBefore), Show::money($row->weighedAfter)),
            ]).self::balance($row->balanceBefore(), $row->balanceAfter(), $row->paid);
        }, $rows);
    }

    /**
     * @param  list<ReservationChargeDelta>  $rows
     * @return list<string>
     */
    private static function reservations(array $rows): array
    {
        $reservations = Reservation::query()->with('customer')->findMany(array_map(fn ($row) => $row->reservationId, $rows))->keyBy('id');

        return array_map(function (ReservationChargeDelta $row) use ($reservations): string {
            $reservation = $reservations->get($row->reservationId);
            [$before, $after] = [$row->before, $row->after];
            [$template, $from, $to] = match (true) {
                $before->total()->isFinalized() || $after->total()->isFinalized() => [__(':reservation: total :change'), $before->total(), $after->total()],
                $before->cowShare->amount?->piasters !== $after->cowShare->amount?->piasters => [__(':reservation: cow share :change'), $before->cowShare, $after->cowShare],
                default => [__(':reservation: slaughtering fee :change'), $before->slaughterFee, $after->slaughterFee],
            };

            return strtr($template, [
                ':reservation' => $reservation === null ? '' : Show::join($reservation->reference, $reservation->customer->name),
                ':change' => self::change($from, $to),
            ]).self::balance($row->balanceBefore(), $row->balanceAfter(), $row->netPaid);
        }, $rows);
    }

    /** What stays to be paid, or was paid too much. Left out while nothing was paid: it would repeat the total. */
    private static function balance(?Money $before, ?Money $after, Money $paid): string
    {
        if ($after === null || $paid->isZero()) {
            return '';
        }

        return __(', ').match (true) {
            $after->isNegative() => __('overpaid :amount', ['amount' => Show::money($after->negated())]),
            $before === null || $before->isNegative() => __('remaining :amount', ['amount' => Show::money($after)]),
            default => __('remaining :amount', ['amount' => Show::change(Show::money($before), Show::money($after))]),
        };
    }

    private static function change(ChargeResult $before, ChargeResult $after): string
    {
        return Show::change(Show::shortCharge($before), Show::shortCharge($after));
    }
}
