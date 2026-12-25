<?php

declare(strict_types=1);

namespace App\Filament\Resources\Seasons\RelationManagers;

use App\Domain\Farms\FarmSeasonPrice;
use App\Filament\Support\RefreshesTogether;
use App\Filament\Support\Show;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class FarmPricesRelationManager extends RelationManager
{
    use RefreshesTogether;

    protected static string $relationship = 'farmPrices';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Farm prices');
    }

    public function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('Nothing here yet'))
            ->modifyQueryUsing(fn (Builder $query) => $query->with('farm'))
            ->columns([
                TextColumn::make('farm.name')->label(__('Farm')),
                TextColumn::make('price')->label(__('Farm price per kg'))->state(fn (FarmSeasonPrice $record): string => Show::money($record->purchase_price_per_kg)),
                TextColumn::make('set_at')->label(__('Set at'))->state(fn (FarmSeasonPrice $record): ?string => Show::dateTime($record->price_set_at))->placeholder('—'),
            ]);
    }
}
