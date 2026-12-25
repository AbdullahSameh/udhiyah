<?php

declare(strict_types=1);

namespace App\Filament\Resources\CowGroups\Tables;

use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Groups\GroupMember;
use App\Domain\Groups\GroupStatus;
use App\Domain\Seasons\Season;
use App\Filament\Support\Fields;
use App\Filament\Support\Show;
use App\Support\ShareFraction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CowGroupsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['season', 'activeCow', 'activeMembers']))
            ->searchable()
            ->searchPlaceholder(fn (): string => __('Reference'))
            ->searchUsing(fn (Builder $query, string $search) => $query->whereKey(CowGroup::findByReference($search)?->id))
            ->columns([
                TextColumn::make('id')->label(__('Reference'))->sortable()->state(fn (CowGroup $record): string => $record->reference),
                TextColumn::make('season.name')->label(__('Season'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')->label(__('Status'))->badge()->color(fn (CowGroup $record): string => $record->isOpen() ? 'success' : 'gray')
                    ->state(fn (CowGroup $record): string => Show::groupStatus($record->status)),
                TextColumn::make('participants')->label(__('Participants'))
                    ->state(fn (CowGroup $record): string => Show::outOf($record->activeMembers->count(), GroupAllocationService::MAX_PARTICIPANTS)),
                TextColumn::make('available')->label(__('Not booked yet'))->state(fn (CowGroup $record): string => Show::units(
                    ShareFraction::TOTAL_UNITS - (int) $record->activeMembers->sum(fn (GroupMember $member) => $member->share_units),
                )),
                TextColumn::make('cow')->label(__('Cow'))->state(fn (CowGroup $record): ?string => $record->activeCow?->reference)->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('season_id')->label(__('Season'))->default(Fields::currentSeasonId(...))
                    ->options(fn (): array => Season::query()->orderByDesc('year')->pluck('name', 'id')->all()),
                SelectFilter::make('status')->label(__('Status'))->options(fn (): array => collect(GroupStatus::cases())
                    ->mapWithKeys(fn (GroupStatus $status) => [$status->value => Show::groupStatus($status)])->all()),
            ])
            ->recordActions([ViewAction::make()]);
    }
}
