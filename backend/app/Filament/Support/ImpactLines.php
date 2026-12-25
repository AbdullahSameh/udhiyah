<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmPriceChangeImpact;
use App\Domain\Farms\WeightChangeImpact;
use App\Domain\Pricing\ChargeResult;
use App\Domain\Pricing\ReservationChargeDelta;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\PriceChangeImpact;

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

        return $lines;
    }

    /** @return list<string> */
    public static function farm(FarmPriceChangeImpact $impact): array
    {
        $orders = FarmOrder::query()->findMany(array_map(fn ($row) => $row->farmOrderId, $impact->affected()))->keyBy('id');

        return array_map(function ($row) use ($orders): string {
            $isFinal = $row->payableBefore->isFinalized() || $row->payableAfter->isFinalized();

            return strtr($isFinal ? __(':order: total :change') : __(':order: weighed cows :change'), [
                ':order' => $orders->get($row->farmOrderId)->reference ?? '',
                ':change' => $isFinal
                    ? self::change($row->payableBefore, $row->payableAfter)
                    : Show::change(Show::money($row->weighedBefore), Show::money($row->weighedAfter)),
            ]);
        }, $impact->affected());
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
            ]);
        }, $rows);
    }

    private static function change(ChargeResult $before, ChargeResult $after): string
    {
        return Show::change(Show::shortCharge($before), Show::shortCharge($after));
    }
}
