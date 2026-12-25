<?php

declare(strict_types=1);

namespace App\Filament\Resources\FinancialAccounts\Actions;

use App\Domain\Finance\AccountService;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\FinancialAccounts\Schemas\FinancialAccountForm;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;

class FinancialAccountActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        return [
            DomainAction::make('rename', fn (ActorContext $actor, array $data, FinancialAccount $record) => app(AccountService::class)
                ->rename($actor, $record, $data['name'], (int) $data['version']), ['account_name_taken' => 'name'])
                ->label(__('Rename'))
                ->fillForm(fn (FinancialAccount $record): array => ['version' => $record->version, 'name' => $record->name])
                ->schema([Fields::version(), FinancialAccountForm::name()]),
            DomainAction::make('setOpeningBalance', fn (ActorContext $actor, array $data, FinancialAccount $record) => app(AccountService::class)->setOpeningBalance(
                $actor,
                $record,
                Money::parseNonNegative((string) $data['opening_balance']),
                CarbonImmutable::parse($data['opening_balance_on']),
                $data['reason'],
                (int) $data['version'],
            ), ['account_has_earlier_transactions' => 'opening_balance_on'])
                ->label(__('Change the opening balance'))->color('gray')
                ->fillForm(fn (FinancialAccount $record): array => [
                    'version' => $record->version,
                    'opening_balance' => $record->opening_balance->format(),
                    'opening_balance_on' => $record->opening_balance_on->toDateString(),
                ])
                ->schema([Fields::version(), ...FinancialAccountForm::opening(), Fields::reason()]),
            self::activation('deactivate', false)->label(__('Deactivate'))->color('danger')
                ->modalDescription(__('No new money can be recorded on it. Its balance and transactions stay.')),
            self::activation('activate', true)->label(__('Activate')),
        ];
    }

    private static function activation(string $name, bool $active): Action
    {
        return DomainAction::make($name, fn (ActorContext $actor, array $data, FinancialAccount $record) => app(AccountService::class)
            ->setActive($actor, $record, $active, $record->version))
            ->requiresConfirmation()
            ->visible(fn (FinancialAccount $record): bool => $record->is_active !== $active);
    }
}
