<?php

declare(strict_types=1);

namespace App\Filament\Resources\CowGroups\RelationManagers;

use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Groups\GroupMember;
use App\Domain\Groups\GroupStatus;
use App\Domain\Shared\ActorContext;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use App\Filament\Support\RefreshesTogether;
use App\Filament\Support\Show;
use Filament\Forms\Components\Select;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class MembersRelationManager extends RelationManager
{
    use RefreshesTogether;

    protected static string $relationship = 'members';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Members');
    }

    public function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('Nothing here yet'))
            ->defaultSort('id')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['reservation.customer', 'group.season']))
            ->columns([
                TextColumn::make('reservation')->label(__('Reservation'))->state(fn (GroupMember $record): string => $record->reservation->reference),
                TextColumn::make('reservation.customer.name')->label(__('Customer')),
                TextColumn::make('reservation.beneficiary_name')->label(__('On behalf of'))->placeholder('—'),
                TextColumn::make('share')->label(__('Share'))->state(fn (GroupMember $record): string => Show::share($record->share())),
                TextColumn::make('started_at')->label(__('Joined at'))->state(fn (GroupMember $record): ?string => Show::dateTime($record->started_at)),
                TextColumn::make('end')->label(__('Status'))->state(fn (GroupMember $record): string => Show::memberEndReason($record->end_reason)),
                TextColumn::make('ended_at')->label(__('Left at'))->state(fn (GroupMember $record): ?string => Show::dateTime($record->ended_at))->placeholder('—'),
            ])
            ->filters([
                Filter::make('in_group')->label(__('Only who is in the group now'))->default()->query(fn (Builder $query) => $query->whereNull('ended_at')),
            ])
            ->recordActions([
                DomainAction::make('moveMember', fn (ActorContext $actor, array $data, GroupMember $record) => app(GroupAllocationService::class)->moveMember(
                    $actor, $record, CowGroup::query()->findOrFail($data['group_id']), $data['reason'],
                ), ['group_capacity_exceeded' => 'group_id', 'participant_limit_reached' => 'group_id'])
                    ->label(__('Move to another group'))
                    ->schema([
                        Select::make('group_id')->label(__('Group'))->required()->searchable()->options(fn (GroupMember $record): array => CowGroup::query()
                            ->where(['season_id' => $record->season_id, 'status' => GroupStatus::Open])->whereKeyNot($record->group_id)->orderBy('id')->get()
                            ->mapWithKeys(fn (CowGroup $group) => [$group->id => Show::join($group->reference, __('Not booked yet').': '
                                .Show::units(app(GroupAllocationService::class)->state($group)->availableUnits))])->all()),
                        Fields::reason(),
                    ])
                    ->visible(self::canChange(...)),
                DomainAction::make('removeMember', fn (ActorContext $actor, array $data, GroupMember $record) => app(GroupAllocationService::class)->removeMember($actor, $record, $data['reason']))
                    ->label(__('Remove from the group'))
                    ->color('danger')
                    ->modalDescription(__('The reservation stays active and can join another group.'))
                    ->schema([Fields::reason()])
                    ->visible(self::canChange(...)),
            ]);
    }

    private static function canChange(GroupMember $record): bool
    {
        return $record->ended_at === null && $record->group->isOpen() && $record->group->season->isOpen();
    }
}
