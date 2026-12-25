<?php

declare(strict_types=1);

namespace App\Filament\Reports;

use App\Domain\Finance\BalanceService;
use App\Domain\Finance\ReservationBalance;
use App\Domain\Pricing\ChargeResult;
use App\Domain\Reservations\Reservation;
use App\Filament\Resources\Reservations\ReservationResource;
use App\Filament\Support\Show;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;

/** Reservations with their money, for the customer report and the exported list. */
final class ReservationRows
{
    /** @return list<ReportColumn> */
    public static function columns(): array
    {
        return [
            new ReportColumn('reference', __('Reference')),
            new ReportColumn('customer', __('Customer')),
            new ReportColumn('phone', __('Mobile number')),
            new ReportColumn('beneficiary', __('On behalf of')),
            new ReportColumn('share', __('Share')),
            new ReportColumn('group', __('Group')),
            new ReportColumn('status', __('Status')),
            new ReportColumn('cow_share', __('Cow share'), true),
            new ReportColumn('slaughter_fee', __('Slaughtering fee'), true),
            new ReportColumn('total', __('Total'), true),
            new ReportColumn('paid', __('Paid'), true),
            new ReportColumn('kept', __('Kept'), true),
            new ReportColumn('remaining', __('Remaining'), true),
            new ReportColumn('overpaid', __('Overpaid'), true),
        ];
    }

    /**
     * @param  list<ReservationBalance>  $balances
     * @return list<array<string, Money|ChargeResult|string|null>>
     */
    public static function rows(array $balances): array
    {
        Collection::make(array_map(fn (ReservationBalance $b) => $b->reservation, $balances))->loadMissing(['customer.primaryPhone', 'activeMembership.group']);

        return array_map(fn (ReservationBalance $b) => [
            'reference' => $b->reservation->reference,
            'customer' => $b->reservation->customer->name,
            'phone' => $b->reservation->customer->primaryPhone?->local(),
            'beneficiary' => $b->reservation->beneficiary_name,
            'share' => Show::share($b->reservation->share()),
            'group' => $b->reservation->activeMembership?->group->reference,
            'status' => Show::reservationStatus($b->reservation->status),
            'cow_share' => $b->charge->cowShare,
            'slaughter_fee' => $b->charge->slaughterFee,
            'total' => $b->charge->total(),
            'paid' => $b->netPaid,
            'kept' => $b->kept,
            'remaining' => $b->remaining() ?? __('Not final'),
            'overpaid' => $b->overpaid() ?? __('Not final'),
        ], $balances);
    }

    /**
     * @param  list<ReservationBalance>  $balances
     * @return list<string>
     */
    public static function urls(array $balances): array
    {
        return array_map(fn (ReservationBalance $b) => ReservationResource::getUrl('view', ['record' => $b->reservation]), $balances);
    }

    /** @param Collection<int, Reservation> $reservations */
    public static function table(Collection $reservations): ReportTable
    {
        return new ReportTable(__('reservations'), self::columns(), self::rows(app(BalanceService::class)->reservations($reservations)));
    }
}
