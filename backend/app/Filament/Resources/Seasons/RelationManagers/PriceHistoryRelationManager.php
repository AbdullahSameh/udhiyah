<?php

declare(strict_types=1);

namespace App\Filament\Resources\Seasons\RelationManagers;

use App\Domain\Seasons\SeasonPriceChange;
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
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('changedBy'))
            ->columns([
                TextColumn::make('field')->label(__('Value'))->state(fn (SeasonPriceChange $record): string => Show::seasonPriceField($record->field)),
                TextColumn::make('old')->label(__('Before'))->state(fn (SeasonPriceChange $record): string => Show::seasonPrice($record->field, $record->old_value)),
                TextColumn::make('new')->label(__('After'))->state(fn (SeasonPriceChange $record): string => Show::seasonPrice($record->field, $record->new_value)),
                TextColumn::make('reason')->label(__('Reason'))->placeholder('—')->wrap(),
                TextColumn::make('changed_by')->label(__('Changed by'))->state(fn (SeasonPriceChange $record): string => $record->changedBy->name),
                TextColumn::make('changed_at')->label(__('Changed at'))->state(fn (SeasonPriceChange $record): ?string => Show::dateTime($record->changed_at)),
            ]);
    }
}
