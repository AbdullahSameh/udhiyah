<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Domain\Customers\Customer;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\BalanceService;
use App\Domain\Finance\CustomerSummary;
use App\Domain\Finance\FarmSummary;
use App\Domain\Finance\ReservationBalance;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Presentation\Show;
use Closure;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;

/** What was paid and what is still open, on the page of a reservation, order, customer or farm. */
final class BalanceLines
{
    /** @return list<TextEntry> */
    public static function reservation(): array
    {
        $balance = fn (Reservation $record): ReservationBalance => app(BalanceService::class)->reservation($record);

        return [
            TextEntry::make('paid')->label(__('Paid'))->state(fn (Reservation $record): string => Show::money($balance($record)->netPaid)),
            TextEntry::make('kept')->label(__('Kept'))->state(fn (Reservation $record): string => Show::money($record->kept_amount))
                ->helperText(fn (Reservation $record): ?string => $record->kept_reason)
                ->visible(fn (Reservation $record): bool => ! $record->kept_amount->isZero()),
            TextEntry::make('settlement')->label(__('State of payment'))->badge()
                ->state(fn (Reservation $record): string => Show::reservationSettlement($balance($record)))
                ->color(fn (Reservation $record): string => Show::settlementColor($balance($record)->balance()))
                ->helperText(fn (Reservation $record): ?string => $record->isActive() || ! $record->season->isOpen() || $balance($record)->overpaid()?->isZero() !== false
                    ? null : __('Nothing happens to it by itself. Refund it, move it to another reservation, or record what you keep.')),
        ];
    }

    /** @return list<TextEntry> */
    public static function farmOrder(): array
    {
        return [
            TextEntry::make('paid')->label(__('Paid'))->state(fn (FarmOrder $record): string => Show::money(app(BalanceService::class)->farmOrderPaid($record))),
            TextEntry::make('settlement')->label(__('State of payment'))->badge()
                ->state(fn (FarmOrder $record): string => Show::farmOrderSettlement(app(BalanceService::class)->farmOrder($record)))
                ->color(fn (FarmOrder $record): string => Show::settlementColor(app(BalanceService::class)->farmOrder($record)->balance())),
        ];
    }

    public static function customer(): Section
    {
        $line = fn (string $name, string $label, Closure $amount): TextEntry => TextEntry::make($name)->label($label)
            ->state(fn (Customer $record): string => $amount(app(BalanceService::class)->customer($record, self::season())));

        return self::ofSeason([
            $line('total', __('Total'), fn (CustomerSummary $s): string => Show::sum($s->hasFinal(), $s->total())),
            $line('paid', __('Paid'), fn (CustomerSummary $s): string => Show::money($s->netPaid())),
            $line('remaining', __('Remaining'), fn (CustomerSummary $s): string => Show::sum($s->hasFinal(), $s->remaining())),
            $line('overpaid', __('Overpaid'), fn (CustomerSummary $s): string => Show::sum($s->hasFinal(), $s->overpaid())),
            $line('cancelled_credit', __('Credit on cancelled reservations'), fn (CustomerSummary $s): string => Show::money($s->creditOnCancelled())),
            $line('unallocated', __('Paid but on no reservation'), fn (CustomerSummary $s): string => Show::money($s->unallocatedCredit)),
            $line('not_final', __('Reservations without a final amount'), fn (CustomerSummary $s): string => (string) $s->notFinalCount()),
        ]);
    }

    public static function farm(): Section
    {
        $line = fn (string $name, string $label, Closure $amount): TextEntry => TextEntry::make($name)->label($label)
            ->state(fn (Farm $record): string => $amount(app(BalanceService::class)->farm($record, self::season())));

        return self::ofSeason([
            $line('payable', __('Total for the farm'), fn (FarmSummary $s): string => Show::sum($s->hasFinal(), $s->payable())),
            $line('paid', __('Paid'), fn (FarmSummary $s): string => Show::money($s->paid())),
            $line('remaining', __('Remaining'), fn (FarmSummary $s): string => Show::sum($s->hasFinal(), $s->remaining())),
            $line('overpaid', __('Overpaid'), fn (FarmSummary $s): string => Show::sum($s->hasFinal(), $s->overpaid())),
            $line('unallocated', __('Paid but on no order'), fn (FarmSummary $s): string => Show::money($s->unallocated)),
            $line('not_final', __('Orders not final'), fn (FarmSummary $s): string => (string) $s->notFinalCount()),
        ]);
    }

    /** @param list<TextEntry> $lines */
    private static function ofSeason(array $lines): Section
    {
        return Section::make(fn (): string => __('Money in :season', ['season' => Season::query()->find(Fields::currentSeasonId())->name ?? '']))
            ->columns(3)->columnSpanFull()->components($lines)
            ->visible(fn (): bool => Fields::currentSeasonId() !== null);
    }

    private static function season(): Season
    {
        return Season::query()->findOrFail(Fields::currentSeasonId());
    }
}
