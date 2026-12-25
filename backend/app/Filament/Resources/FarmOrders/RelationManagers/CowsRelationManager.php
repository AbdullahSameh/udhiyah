<?php

declare(strict_types=1);

namespace App\Filament\Resources\FarmOrders\RelationManagers;

use App\Domain\Farms\Cow;
use App\Domain\Pricing\ChargeCalculator;
use App\Filament\Resources\FarmOrders\Actions\CowActions;
use App\Filament\Support\RefreshesTogether;
use App\Filament\Support\Show;
use Filament\Actions\ActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CowsRelationManager extends RelationManager
{
    use RefreshesTogether;

    protected static string $relationship = 'cows';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Cows');
    }

    public function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('Nothing here yet'))
            ->defaultSort('id')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['season', 'activeAssignment.group']))
            ->columns([
                TextColumn::make('id')->label(__('Reference'))->state(fn (Cow $record): string => $record->reference),
                TextColumn::make('tag')->label(__('Tag number'))->placeholder('—'),
                TextColumn::make('weight')->label(__('Weight'))->state(fn (Cow $record): string => Show::weight($record->weight_kg)),
                TextColumn::make('group')->label(__('Group'))->state(fn (Cow $record): ?string => $record->activeAssignment?->group->reference)->placeholder('—'),
                TextColumn::make('purchase')->label(__('Paid to the farm'))
                    ->state(fn (Cow $record): string => $record->isRemoved() ? '—' : Show::shortCharge(app(ChargeCalculator::class)->cowPurchaseValue($record))),
                TextColumn::make('selling')->label(__('Selling value'))
                    ->state(fn (Cow $record): string => $record->isRemoved() ? '—' : Show::shortCharge(app(ChargeCalculator::class)->cowSellingValue($record))),
                TextColumn::make('removed_reason')->label(__('Removed because'))->placeholder('—')->wrap(),
            ])
            ->recordActions([ActionGroup::make(CowActions::all())]);
    }
}
