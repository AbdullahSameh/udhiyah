<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reservations\Tables;

use App\Domain\Customers\Customer;
use App\Domain\Finance\BalanceService;
use App\Domain\Pricing\ChargeCalculator;
use App\Domain\Reports\ReportService;
use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationStatus;
use App\Domain\Seasons\Season;
use App\Filament\Resources\Reservations\Actions\ReservationActions;
use App\Filament\Support\Fields;
use App\Filament\Support\Show;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReservationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => app(BalanceService::class)->selectNetPaid($query)->with(['customer', ...ChargeCalculator::RESERVATION_RELATIONS]))
            ->searchable()
            ->searchPlaceholder(fn (): string => __('Name, number or reference'))
            ->searchUsing(function (Builder $query, string $search): void {
                $reservation = Reservation::findByReference($search);
                $reservation === null
                    ? $query->whereIn('customer_id', Customer::query()->matching($search)->select('id'))
                    : $query->whereKey($reservation->id);
            })
            ->columns([
                TextColumn::make('id')->label(__('Reference'))->sortable()->state(fn (Reservation $record): string => $record->reference),
                TextColumn::make('customer.name')->label(__('Customer')),
                TextColumn::make('beneficiary_name')->label(__('On behalf of'))->placeholder('—'),
                TextColumn::make('season.name')->label(__('Season'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('share')->label(__('Share'))->state(fn (Reservation $record): string => Show::share($record->share())),
                TextColumn::make('group')->label(__('Group'))->state(fn (Reservation $record): ?string => $record->activeMembership?->group->reference)->placeholder('—'),
                TextColumn::make('status')->label(__('Status'))->badge()->color(fn (Reservation $record): string => $record->isActive() ? 'success' : 'gray')
                    ->state(fn (Reservation $record): string => Show::reservationStatus($record->status)),
                TextColumn::make('total')->label(__('Total'))
                    ->state(fn (Reservation $record): string => Show::shortCharge(app(ChargeCalculator::class)->reservationCharge($record)->total())),
                TextColumn::make('paid')->label(__('Paid'))->state(fn (Reservation $record): string => Show::money(app(BalanceService::class)->ofRow($record)->netPaid)),
                TextColumn::make('settlement')->label(__('State of payment'))->badge()
                    ->state(fn (Reservation $record): string => Show::reservationSettlement(app(BalanceService::class)->ofRow($record)))
                    ->color(fn (Reservation $record): string => Show::settlementColor(app(BalanceService::class)->ofRow($record)->balance())),
            ])
            ->filters([
                SelectFilter::make('season_id')->label(__('Season'))->default(Fields::currentSeasonId(...))
                    ->options(fn (): array => Season::query()->orderByDesc('year')->pluck('name', 'id')->all()),
                SelectFilter::make('status')->label(__('Status'))->options(fn (): array => collect(ReservationStatus::cases())
                    ->mapWithKeys(fn (ReservationStatus $status) => [$status->value => Show::reservationStatus($status)])->all()),
                // What someone owes is never stored, so the filter asks for the reservations that owe something.
                Filter::make('not_fully_paid')->label(__('Not fully paid'))->toggle()
                    ->query(function (Builder $query, HasTable $livewire): void {
                        $season = $livewire->getTableFilterState('season_id')['value'] ?? null;
                        $query->whereKey(app(ReportService::class)->owingReservationIds(blank($season) ? null : (int) $season));
                    }),
            ])
            ->recordActions([ViewAction::make(), ActionGroup::make([ReservationActions::recordPayment(), ...ReservationActions::change()])]);
    }
}
