<?php

declare(strict_types=1);

namespace App\Filament\Resources\FinancialAccounts;

use App\Domain\Finance\FinancialAccount;
use App\Filament\Resources\FinancialAccounts\Pages\CreateFinancialAccount;
use App\Filament\Resources\FinancialAccounts\Pages\ListFinancialAccounts;
use App\Filament\Resources\FinancialAccounts\Pages\ViewFinancialAccount;
use App\Filament\Resources\FinancialAccounts\Schemas\FinancialAccountForm;
use App\Filament\Resources\FinancialAccounts\Schemas\FinancialAccountInfolist;
use App\Filament\Resources\FinancialAccounts\Tables\FinancialAccountsTable;
use App\Filament\Support\NavigationGroup;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class FinancialAccountResource extends Resource
{
    protected static ?string $model = FinancialAccount::class;

    protected static ?string $slug = 'accounts';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWallet;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Money;

    protected static ?int $navigationSort = 2;

    public static function getModelLabel(): string
    {
        return __('account');
    }

    public static function getPluralModelLabel(): string
    {
        return __('accounts');
    }

    public static function hasRecordTitle(): bool
    {
        return true;
    }

    public static function getRecordTitle(?Model $record): ?string
    {
        return $record instanceof FinancialAccount ? $record->name : null;
    }

    public static function form(Schema $schema): Schema
    {
        return FinancialAccountForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return FinancialAccountInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return FinancialAccountsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFinancialAccounts::route('/'),
            'create' => CreateFinancialAccount::route('/create'),
            'view' => ViewFinancialAccount::route('/{record}'),
        ];
    }
}
