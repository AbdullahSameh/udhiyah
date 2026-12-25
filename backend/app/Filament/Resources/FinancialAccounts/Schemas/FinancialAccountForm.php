<?php

declare(strict_types=1);

namespace App\Filament\Resources\FinancialAccounts\Schemas;

use App\Domain\Finance\AccountKind;
use App\Domain\Finance\AccountService;
use App\Filament\Support\MoneyFields;
use App\Filament\Support\Show;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class FinancialAccountForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            self::name(),
            Select::make('kind')->label(__('Kind'))->required()->options(fn (): array => collect(AccountKind::cases())
                ->mapWithKeys(fn (AccountKind $kind) => [$kind->value => Show::accountKind($kind)])->all()),
            ...self::opening(),
        ]);
    }

    public static function name(): TextInput
    {
        return TextInput::make('name')->label(__('Name'))->required()->maxLength(AccountService::MAX_NAME);
    }

    /** @return list<Field> */
    public static function opening(): array
    {
        return [
            MoneyFields::amount('opening_balance', __('Opening balance'), zeroAllowed: true)
                ->helperText(__('What was in the account before the first transaction recorded here. Enter 0 if it was empty.')),
            MoneyFields::date('opening_balance_on', __('Date of the opening balance'))
                ->helperText(__('No transaction of this account can be older than this date.')),
        ];
    }
}
