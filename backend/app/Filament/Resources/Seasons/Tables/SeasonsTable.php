<?php

declare(strict_types=1);

namespace App\Filament\Resources\Seasons\Tables;

use App\Domain\Seasons\Season;
use App\Filament\Resources\Seasons\Actions\SeasonActions;
use App\Filament\Support\Show;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SeasonsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('year', 'desc')
            ->columns([
                TextColumn::make('name')->label(__('Name'))->searchable(),
                TextColumn::make('year')->label(__('Year'))->sortable(),
                TextColumn::make('status')->label(__('Status'))->badge()->color(fn (Season $record): string => $record->isOpen() ? 'success' : 'gray')
                    ->state(fn (Season $record): string => Show::seasonStatus($record->status)),
                TextColumn::make('current')->label(__('Current season'))->state(fn (Season $record): string => $record->is_current ? __('Yes') : ''),
                TextColumn::make('selling_price')->label(__('Selling price per kg'))
                    ->state(fn (Season $record): string => Show::money($record->selling_price_per_kg)),
                TextColumn::make('slaughter_fee')->label(__('Slaughtering fee per cow'))
                    ->state(fn (Season $record): string => Show::fee($record->slaughter_fee_per_cow)),
            ])
            ->recordActions([ViewAction::make(), ActionGroup::make(SeasonActions::all())]);
    }
}
