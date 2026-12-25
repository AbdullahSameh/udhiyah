<?php

declare(strict_types=1);

namespace App\Filament\Resources\FinancialAccounts\Schemas;

use App\Domain\Finance\BalanceService;
use App\Domain\Finance\FinancialAccount;
use App\Filament\Support\Show;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class FinancialAccountInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Account'))->columns(3)->columnSpanFull()->components([
                TextEntry::make('name')->label(__('Name')),
                TextEntry::make('kind')->label(__('Kind'))->state(fn (FinancialAccount $record): string => Show::accountKind($record->kind)),
                TextEntry::make('is_active')->label(__('Status'))->badge()->color(fn (FinancialAccount $record): string => $record->is_active ? 'success' : 'gray')
                    ->state(fn (FinancialAccount $record): string => Show::accountStatus($record)),
                TextEntry::make('balance')->label(__('Balance now'))->weight('bold')
                    ->state(fn (FinancialAccount $record): string => Show::money(app(BalanceService::class)->account($record))),
                TextEntry::make('opening_balance')->label(__('Opening balance'))->state(fn (FinancialAccount $record): string => Show::money($record->opening_balance)),
                TextEntry::make('opening_balance_on')->label(__('Date of the opening balance'))->date('Y-m-d'),
            ]),
        ]);
    }
}
