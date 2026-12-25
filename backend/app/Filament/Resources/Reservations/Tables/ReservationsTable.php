<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reservations\Tables;

use App\Domain\Customers\Customer;
use App\Domain\Pricing\ChargeCalculator;
use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationStatus;
use App\Domain\Seasons\Season;
use App\Filament\Resources\Reservations\Actions\ReservationActions;
use App\Filament\Support\Fields;
use App\Filament\Support\Show;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReservationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['customer', ...ChargeCalculator::RESERVATION_RELATIONS]))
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
            ])
            ->filters([
                SelectFilter::make('season_id')->label(__('Season'))->default(Fields::currentSeasonId(...))
                    ->options(fn (): array => Season::query()->orderByDesc('year')->pluck('name', 'id')->all()),
                SelectFilter::make('status')->label(__('Status'))->options(fn (): array => collect(ReservationStatus::cases())
                    ->mapWithKeys(fn (ReservationStatus $status) => [$status->value => Show::reservationStatus($status)])->all()),
            ])
            ->recordActions([ViewAction::make(), ActionGroup::make(ReservationActions::all())]);
    }
}
