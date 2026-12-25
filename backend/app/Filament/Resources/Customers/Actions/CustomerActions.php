<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Actions;

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerService;
use App\Domain\Finance\BalanceService;
use App\Domain\Finance\RefundData;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonStatus;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\Transactions\Actions\TransactionActions;
use App\Filament\Resources\Transactions\Schemas\TransactionForm;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use App\Filament\Support\MoneyFields;
use App\Support\Money;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;

class CustomerActions
{
    public const array PHONE_ERRORS = ['invalid_phone' => 'phone', 'phone_required' => 'phone', 'phone_already_registered' => 'phone', 'phone_limit_reached' => 'phone'];

    /** @return list<Action> */
    public static function all(): array
    {
        $credit = fn (Customer $customer, mixed $seasonId): Money => blank($seasonId) ? Money::zero() : app(BalanceService::class)->customerCredit($customer->id, (int) $seasonId);

        return [
            TransactionActions::customerPayment('recordPayment')
                ->fillForm(fn (Customer $record): array => TransactionForm::filled(['customer_id' => $record->id])),
            // Money on a reservation is refunded on the page of the reservation.
            TransactionActions::refund('refundCredit', fn (Customer $record, array $data) => RefundData::forCredit(
                Season::query()->findOrFail($data['season_id']), $record, MoneyFields::toMovement($data), $data['purpose'],
            ))
                ->label(__('Refund the credit'))
                ->modalDescription(__('For money that is on no reservation.'))
                ->fillForm(function (Customer $record) use ($credit): array {
                    $season = self::seasonsWithCredit($record, $credit)[0] ?? null;

                    return TransactionForm::filled(['season_id' => $season, 'amount' => $credit($record, $season)->format()]);
                })
                ->visible(fn (Customer $record): bool => self::seasonsWithCredit($record, $credit) !== []),
            DomainAction::make('rename', fn (ActorContext $actor, array $data, Customer $record) => app(CustomerService::class)->rename($actor, $record, $data['name'], $data['reason']))
                ->label(__('Rename'))
                ->fillForm(fn (Customer $record): array => ['name' => $record->name])
                ->schema([
                    TextInput::make('name')->label(__('Name'))->required()->maxLength(CustomerService::MAX_NAME),
                    Fields::reason(),
                ]),
            DomainAction::make('addPhone', fn (ActorContext $actor, array $data, Customer $record) => app(CustomerService::class)->addPhone($actor, $record, $data['phone']), self::PHONE_ERRORS)
                ->label(__('Add a number'))
                ->schema([Fields::phone('phone', __('Mobile number'))->required()])
                ->visible(fn (Customer $record): bool => $record->phones()->count() < CustomerService::MAX_PHONES),
            DomainAction::make('editDetails', fn (ActorContext $actor, array $data, Customer $record) => app(CustomerService::class)
                ->updateNotes($actor, $record, $data['notes'] ?? null))
                ->label(__('Edit details'))->color('gray')
                ->fillForm(fn (Customer $record): array => ['notes' => $record->notes])
                ->schema([Fields::notes()]),
        ];
    }

    /**
     * @param  Closure(Customer, int): Money  $credit
     * @return list<int> open seasons, the current one first
     */
    private static function seasonsWithCredit(Customer $customer, Closure $credit): array
    {
        $open = Season::query()->where('status', SeasonStatus::Open)->orderByDesc('is_current')->orderByDesc('year')->get();

        return array_values($open->map(fn (Season $season) => $season->id)->filter(fn (int $id) => ! $credit($customer, $id)->isZero())->all());
    }
}
