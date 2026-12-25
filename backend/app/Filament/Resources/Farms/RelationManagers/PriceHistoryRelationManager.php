<?php

declare(strict_types=1);

namespace App\Filament\Resources\Farms\RelationManagers;

use App\Domain\Farms\FarmSeasonPriceChange;
use App\Filament\Support\RefreshesTogether;
use App\Filament\Support\Show;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PriceHistoryRelationManager extends RelationManager
{
    use RefreshesTogether;

    protected static string $relationship = 'priceChanges';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Price history');
    }

    public function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('Nothing here yet'))
            ->defaultSort('changed_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['changedBy', 'seasonPrice.season']))
            ->columns([
                TextColumn::make('seasonPrice.season.name')->label(__('Season')),
                TextColumn::make('old')->label(__('Before'))->state(fn (FarmSeasonPriceChange $record): string => Show::money($record->old_price_per_kg)),
                TextColumn::make('new')->label(__('After'))->state(fn (FarmSeasonPriceChange $record): string => Show::money($record->new_price_per_kg)),
                TextColumn::make('reason')->label(__('Reason'))->placeholder('—')->wrap(),
                TextColumn::make('changed_by')->label(__('Changed by'))->state(fn (FarmSeasonPriceChange $record): string => $record->changedBy->name),
                TextColumn::make('changed_at')->label(__('Changed at'))->state(fn (FarmSeasonPriceChange $record): ?string => Show::dateTime($record->changed_at)),
            ]);
    }
}
