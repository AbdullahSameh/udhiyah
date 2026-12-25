<?php

declare(strict_types=1);

namespace App\Filament\Resources\FarmOrders\Tables;

use App\Domain\Farms\FarmOrder;
use App\Domain\Pricing\ChargeCalculator;
use App\Domain\Seasons\Season;
use App\Filament\Support\Fields;
use App\Filament\Support\Show;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class FarmOrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['farm', 'season', 'registeredCows'])->withCount('registeredCows'))
            ->searchable()
            ->searchUsing(function (Builder $query, string $search): void {
                $order = FarmOrder::findByReference($search);
                $order === null
                    ? $query->whereRelation('farm', 'name', 'ilike', '%'.addcslashes($search, '%_\\').'%')
                    : $query->whereKey($order->id);
            })
            ->columns([
                TextColumn::make('id')->label(__('Reference'))->sortable()->state(fn (FarmOrder $record): string => $record->reference),
                TextColumn::make('farm.name')->label(__('Farm')),
                TextColumn::make('season.name')->label(__('Season'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('agreed_count')->label(__('Agreed cows')),
                TextColumn::make('registered_cows_count')->label(__('Registered cows')),
                TextColumn::make('payable')->label(__('Total for the farm'))
                    ->state(fn (FarmOrder $record): string => Show::shortCharge(app(ChargeCalculator::class)->farmOrderPayable($record))),
            ])
            ->filters([
                SelectFilter::make('season_id')->label(__('Season'))->default(Fields::currentSeasonId(...))
                    ->options(fn (): array => Season::query()->orderByDesc('year')->pluck('name', 'id')->all()),
            ])
            ->recordActions([ViewAction::make()]);
    }
}
