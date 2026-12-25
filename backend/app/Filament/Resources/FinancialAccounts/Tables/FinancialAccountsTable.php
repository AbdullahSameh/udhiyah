<?php

declare(strict_types=1);

namespace App\Filament\Resources\FinancialAccounts\Tables;

use App\Domain\Finance\BalanceService;
use App\Domain\Finance\FinancialAccount;
use App\Filament\Support\Show;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class FinancialAccountsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label(__('Name'))->sortable(),
                TextColumn::make('kind')->label(__('Kind'))->state(fn (FinancialAccount $record): string => Show::accountKind($record->kind)),
                // There are only a few accounts, so one query each is fine.
                TextColumn::make('balance')->label(__('Balance now'))->weight('bold')
                    ->state(fn (FinancialAccount $record): string => Show::money(app(BalanceService::class)->account($record))),
                TextColumn::make('is_active')->label(__('Status'))->badge()->color(fn (FinancialAccount $record): string => $record->is_active ? 'success' : 'gray')
                    ->state(fn (FinancialAccount $record): string => Show::accountStatus($record)),
            ])
            ->recordActions([ViewAction::make()]);
    }
}
