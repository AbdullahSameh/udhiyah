<?php

declare(strict_types=1);

namespace App\Filament\Resources\Farms\RelationManagers;

use App\Domain\Farms\FarmSeasonPrice;
use App\Filament\Support\RefreshesTogether;
use App\Filament\Support\Show;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SeasonPricesRelationManager extends RelationManager
{
    use RefreshesTogether;

    protected static string $relationship = 'seasonPrices';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Season prices');
    }

    public function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('Nothing here yet'))
            ->defaultSort('season_id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('season'))
            ->columns([
                TextColumn::make('season.name')->label(__('Season')),
                TextColumn::make('price')->label(__('Farm price per kg'))->state(fn (FarmSeasonPrice $record): string => Show::money($record->purchase_price_per_kg)),
                TextColumn::make('set_at')->label(__('Set at'))->state(fn (FarmSeasonPrice $record): ?string => Show::dateTime($record->price_set_at))->placeholder('—'),
            ]);
    }
}
