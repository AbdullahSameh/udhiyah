<?php

declare(strict_types=1);

namespace App\Filament\Resources\Farms\Tables;

use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmSeasonPrice;
use App\Filament\Support\Fields;
use App\Filament\Support\Show;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class FarmsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['owner', 'seasonPrices']))
            ->columns([
                TextColumn::make('name')->label(__('Name'))->searchable()->sortable(),
                TextColumn::make('owner.name')->label(__('Farm owner'))->searchable(),
                TextColumn::make('location')->label(__('Location'))->placeholder('—'),
                TextColumn::make('price')->label(__('Price this season'))->state(function (Farm $record): string {
                    $seasonId = Fields::currentSeasonId();
                    $price = $record->seasonPrices->first(fn (FarmSeasonPrice $p) => $p->season_id === $seasonId);

                    return Show::money($price?->purchase_price_per_kg);
                }),
            ])
            ->recordActions([ViewAction::make()]);
    }
}
