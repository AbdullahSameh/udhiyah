<?php

declare(strict_types=1);

namespace App\Filament\Resources\FarmOrders\Schemas;

use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmService;
use App\Domain\Pricing\ChargeCalculator;
use App\Filament\Support\BalanceLines;
use App\Filament\Support\Show;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class FarmOrderInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Farm order'))->columns(3)->columnSpanFull()->components([
                TextEntry::make('reference')->label(__('Reference')),
                TextEntry::make('farm.name')->label(__('Farm')),
                TextEntry::make('season.name')->label(__('Season')),
                TextEntry::make('agreed_count')->label(__('Agreed cows')),
                TextEntry::make('registered')->label(__('Registered cows'))->state(fn (FarmOrder $record): int => app(FarmService::class)->counts($record)->registered),
                TextEntry::make('remaining')->label(__('Remaining cows'))->state(fn (FarmOrder $record): int => app(FarmService::class)->counts($record)->remaining),
                TextEntry::make('price')->label(__('Farm price per kg'))->state(fn (FarmOrder $record): string => Show::money($record->agreedPrice()))
                    ->helperText(__('One price for all orders of the farm this season. Change it on the farm page.')),
                TextEntry::make('weighed')->label(__('Value of the cows weighed so far'))
                    ->state(fn (FarmOrder $record): string => Show::money(app(ChargeCalculator::class)->farmOrderWeighedValue($record))),
                TextEntry::make('payable')->label(__('Total for the farm'))
                    ->state(fn (FarmOrder $record): string => Show::charge(app(ChargeCalculator::class)->farmOrderPayable($record))),
                ...BalanceLines::farmOrder(),
                TextEntry::make('notes')->label(__('Notes'))->placeholder('—')->columnSpanFull(),
            ]),
        ]);
    }
}
