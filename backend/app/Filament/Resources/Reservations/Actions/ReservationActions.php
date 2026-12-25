<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reservations\Actions;

use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationService;
use App\Domain\Shared\ActorContext;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use App\Support\ShareFraction;
use Filament\Actions\Action;

class ReservationActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        $canChange = fn (Reservation $record): bool => $record->isActive() && $record->season->isOpen();

        return [
            DomainAction::make('changeShare', fn (ActorContext $actor, array $data, Reservation $record) => app(ReservationService::class)->changeShare(
                $actor, $record, ShareFraction::parse($data['share']), $data['reason'],
            ), ['group_capacity_exceeded' => 'share', 'invalid_share' => 'share'])
                ->label(__('Change share'))
                ->fillForm(fn (Reservation $record): array => ['share' => (string) $record->share()])
                ->schema([Fields::share(), Fields::reason()])
                ->visible($canChange),
            DomainAction::make('cancel', fn (ActorContext $actor, array $data, Reservation $record) => app(ReservationService::class)->cancel($actor, $record, $data['reason']))
                ->label(__('Cancel reservation'))
                ->color('danger')
                ->modalDescription(__('The place in the group becomes free and the customer owes nothing for this reservation. This cannot be undone.'))
                ->schema([Fields::reason()])
                ->visible($canChange),
        ];
    }
}
