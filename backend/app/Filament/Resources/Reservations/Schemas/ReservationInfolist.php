<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reservations\Schemas;

use App\Domain\Pricing\ChargeCalculator;
use App\Domain\Pricing\ReservationCharge;
use App\Domain\Reservations\Reservation;
use App\Filament\Support\BalanceLines;
use App\Filament\Support\Show;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ReservationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Reservation'))->columns(3)->columnSpanFull()->components([
                TextEntry::make('reference')->label(__('Reference')),
                TextEntry::make('customer.name')->label(__('Customer')),
                TextEntry::make('phone')->label(__('Mobile number'))->state(fn (Reservation $record): ?string => $record->customer->primaryPhone?->local()),
                TextEntry::make('beneficiary_name')->label(__('On behalf of'))->placeholder('—'),
                TextEntry::make('season.name')->label(__('Season')),
                TextEntry::make('status')->label(__('Status'))->badge()->color(fn (Reservation $record): string => $record->isActive() ? 'success' : 'gray')
                    ->state(fn (Reservation $record): string => Show::reservationStatus($record->status)),
                TextEntry::make('share')->label(__('Share'))->state(fn (Reservation $record): string => Show::share($record->share())),
                TextEntry::make('group')->label(__('Group'))->state(fn (Reservation $record): ?string => $record->activeMembership?->group->reference)->placeholder('—'),
                TextEntry::make('cow')->label(__('Cow'))->state(fn (Reservation $record): ?string => $record->activeMembership?->group->activeCow?->reference)->placeholder('—'),
                TextEntry::make('cancel_reason')->label(__('Cancelled because'))->visible(fn (Reservation $record): bool => ! $record->isActive())->columnSpanFull(),
                TextEntry::make('notes')->label(__('Notes'))->placeholder('—')->columnSpanFull(),
            ]),
            Section::make(__('What the customer owes'))->columns(3)->columnSpanFull()->components([
                TextEntry::make('cow_share')->label(__('Cow share'))->state(fn (Reservation $record): string => Show::charge(self::chargeOf($record)->cowShare)),
                TextEntry::make('slaughter_fee')->label(__('Slaughtering fee'))->state(fn (Reservation $record): string => Show::charge(self::chargeOf($record)->slaughterFee)),
                TextEntry::make('total')->label(__('Total'))->state(fn (Reservation $record): string => Show::charge(self::chargeOf($record)->total())),
                ...BalanceLines::reservation(),
            ]),
        ]);
    }

    private static function chargeOf(Reservation $reservation): ReservationCharge
    {
        return app(ChargeCalculator::class)->reservationCharge($reservation);
    }
}
