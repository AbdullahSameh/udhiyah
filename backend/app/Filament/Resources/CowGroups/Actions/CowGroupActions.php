<?php

declare(strict_types=1);

namespace App\Filament\Resources\CowGroups\Actions;

use App\Domain\Farms\Cow;
use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationStatus;
use App\Domain\Shared\ActorContext;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use App\Filament\Support\Show;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;

class CowGroupActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        $canChange = fn (CowGroup $record): bool => $record->isOpen() && $record->season->isOpen();

        return [
            DomainAction::make('addMember', fn (ActorContext $actor, array $data, CowGroup $record) => app(GroupAllocationService::class)->addMember(
                $actor, $record, Reservation::query()->findOrFail($data['reservation_id']),
            ))
                ->label(__('Add a reservation'))
                ->schema([
                    Select::make('reservation_id')->label(__('Reservation'))->required()->searchable()
                        ->options(fn (CowGroup $record): array => self::ungroupedReservations($record))
                        ->helperText(__('Active reservations of this season that are not in a group.')),
                ])
                ->visible($canChange),
            DomainAction::make('assignCow', fn (ActorContext $actor, array $data, CowGroup $record) => app(GroupAllocationService::class)->assignCow(
                $actor, $record, Cow::query()->findOrFail($data['cow_id']), replace: filled($data['reason'] ?? null), reason: $data['reason'] ?? null,
            ))
                ->label(fn (CowGroup $record): string => $record->activeCow === null ? __('Assign a cow') : __('Replace the cow'))
                ->color('gray')
                ->schema([
                    Select::make('cow_id')->label(__('Cow'))->required()->searchable()
                        ->options(fn (CowGroup $record): array => self::freeCows($record)),
                    Fields::reason()->visible(fn (CowGroup $record): bool => $record->activeCow !== null),
                ])
                ->visible($canChange),
            DomainAction::make('unassignCow', fn (ActorContext $actor, array $data, CowGroup $record) => app(GroupAllocationService::class)->unassignCow($actor, $record, $data['reason']))
                ->label(__('Take the cow away'))
                ->color('gray')
                ->schema([Fields::reason()])
                ->visible(fn (CowGroup $record): bool => $canChange($record) && $record->activeCow !== null),
            DomainAction::make('closeGroup', fn (ActorContext $actor, array $data, CowGroup $record) => app(GroupAllocationService::class)->closeGroup($actor, $record, $data['reason']))
                ->label(__('Close group'))
                ->color('gray')
                ->modalDescription(__('Members and the cow cannot be changed while the group is closed. A reservation can still be cancelled.'))
                ->schema([Fields::reason()])
                ->visible($canChange),
            DomainAction::make('reopenGroup', fn (ActorContext $actor, array $data, CowGroup $record) => app(GroupAllocationService::class)->reopenGroup($actor, $record, $data['reason']))
                ->label(__('Reopen group'))
                ->schema([Fields::reason()])
                ->visible(fn (CowGroup $record): bool => ! $record->isOpen() && $record->season->isOpen()),
            DomainAction::make('editDetails', fn (ActorContext $actor, array $data, CowGroup $record) => app(GroupAllocationService::class)
                ->updateNotes($actor, $record, $data['notes'] ?? null, (int) $data['version']))
                ->label(__('Edit details'))->color('gray')
                ->fillForm(fn (CowGroup $record): array => ['version' => $record->version, 'notes' => $record->notes])
                ->schema([Fields::version(), Fields::notes()])
                ->visible(fn (CowGroup $record): bool => $record->season->isOpen()),
        ];
    }

    /** @return array<int, string> */
    private static function ungroupedReservations(CowGroup $group): array
    {
        return Reservation::query()
            ->where(['season_id' => $group->season_id, 'status' => ReservationStatus::Active])
            ->whereDoesntHave('activeMembership')
            ->with('customer')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (Reservation $r) => [$r->id => Show::join($r->reference, $r->customer->name, $r->beneficiary_name, Show::share($r->share()))])
            ->all();
    }

    /** @return array<int, string> */
    private static function freeCows(CowGroup $group): array
    {
        return Cow::query()
            ->where('season_id', $group->season_id)
            ->whereNull('removed_at')
            ->whereDoesntHave('activeAssignment')
            ->with('farm')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (Cow $cow) => [$cow->id => Show::join($cow->reference, $cow->tag, Show::weight($cow->weight_kg), $cow->farm->name)])
            ->all();
    }
}
