<?php

declare(strict_types=1);

namespace App\Filament\Resources\Seasons\Schemas;

use App\Domain\Seasons\Season;
use App\Filament\Support\Show;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class SeasonInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Season'))->columns(3)->columnSpanFull()->components([
                TextEntry::make('name')->label(__('Name')),
                TextEntry::make('year')->label(__('Year')),
                TextEntry::make('status')->label(__('Status'))->badge()->color(fn (Season $record): string => $record->isOpen() ? 'success' : 'gray')
                    ->state(fn (Season $record): string => Show::seasonStatus($record->status)),
                TextEntry::make('selling_price')->label(__('Selling price per kg'))
                    ->state(fn (Season $record): string => Show::money($record->selling_price_per_kg)),
                TextEntry::make('slaughter_fee')->label(__('Slaughtering fee per cow'))
                    ->state(fn (Season $record): string => Show::fee($record->slaughter_fee_per_cow)),
                TextEntry::make('current')->label(__('Current season'))->state(fn (Season $record): string => $record->is_current ? __('Yes') : __('No')),
                TextEntry::make('starts_on')->label(__('Starts on'))->date('Y-m-d')->placeholder('—'),
                TextEntry::make('ends_on')->label(__('Ends on'))->date('Y-m-d')->placeholder('—'),
            ]),
        ]);
    }
}
