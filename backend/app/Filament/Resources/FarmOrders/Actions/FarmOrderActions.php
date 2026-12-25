<?php

declare(strict_types=1);

namespace App\Filament\Resources\FarmOrders\Actions;

use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\AllocationService;
use App\Domain\Finance\BalanceService;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\Transactions\Actions\TransactionActions;
use App\Filament\Resources\Transactions\Schemas\TransactionForm;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use App\Filament\Support\MoneyFields;
use App\Support\Money;
use App\Support\WeightKg;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Builder;

class FarmOrderActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        $isOpen = fn (FarmOrder $record): bool => $record->season->isOpen();

        return [
            TransactionActions::farmPayment(seasonIsKnown: true)
                ->fillForm(fn (FarmOrder $record): array => TransactionForm::filled([
                    'season_id' => $record->season_id,
                    'farm_id' => $record->farm_id,
                    'allocations' => [['target' => MoneyFields::targetKey($record)]],
                ]))
                ->visible($isOpen),
            DomainAction::make('moveMoney', fn (ActorContext $actor, array $data, FarmOrder $record) => app(AllocationService::class)->moveMoney(
                $actor, $record, FarmOrder::query()->findOrFail($data['farm_order_id']), Money::parsePositive((string) $data['amount']), $data['reason'],
            ), ['allocation_exceeds_payment' => 'amount', 'invalid_allocation_target' => 'farm_order_id'])
                ->label(__('Move money to another order'))->color('gray')
                ->fillForm(fn (FarmOrder $record): array => ['amount' => app(BalanceService::class)->farmOrder($record)->movable()->format()])
                ->schema([
                    Select::make('farm_order_id')->label(__('To the order'))->required()->options(fn (FarmOrder $record): array => self::otherOrders($record)->get()
                        ->mapWithKeys(fn (FarmOrder $order) => [$order->id => $order->reference])->all()),
                    MoneyFields::amount(),
                    Fields::reason(),
                ])
                ->visible(fn (FarmOrder $record): bool => $isOpen($record) && ! app(BalanceService::class)->farmOrderPaid($record)->isZero() && self::otherOrders($record)->exists()),
            DomainAction::make('registerCow', fn (ActorContext $actor, array $data, FarmOrder $record) => app(FarmService::class)->registerCow(
                $actor, $record, $data['tag'] ?? null, filled($data['weight'] ?? null) ? WeightKg::parse((string) $data['weight']) : null,
            ), ['duplicate_cow_tag' => 'tag', 'invalid_weight' => 'weight'])
                ->label(__('Register a cow'))
                ->schema([
                    TextInput::make('tag')->label(__('Tag number'))->maxLength(FarmService::MAX_TAG),
                    Fields::number('weight', __('Weight in kg'))->helperText(__('You can leave it empty and record it later.')),
                ])
                ->visible($isOpen),
            DomainAction::make('amendCount', fn (ActorContext $actor, array $data, FarmOrder $record) => app(FarmService::class)->amendCount(
                $actor, $record, $data['new_count'], $data['reason'],
            ), ['count_below_registered' => 'new_count', 'invalid_count' => 'new_count'])
                ->label(__('Change the agreed number'))
                ->color('gray')
                ->schema([
                    Fields::current(__('Agreed cows'), fn (FarmOrder $record): int => $record->agreed_count),
                    Fields::integer('new_count', __('New number of cows'), 0, FarmService::MAX_AGREED_COUNT)
                        ->helperText(__('Enter 0 if the order was called off')),
                    Fields::reason(),
                ])
                ->visible($isOpen),
            DomainAction::make('addInstallment', fn (ActorContext $actor, array $data, FarmOrder $record) => app(FarmService::class)->addInstallment(
                $actor, $record, ...self::installment($data),
            ), ['invalid_money' => 'planned_amount'])
                ->label(__('Plan an installment'))
                ->color('gray')
                ->modalDescription(__('This is a reminder of what to pay the farm. It does not record a payment.'))
                ->schema(self::installmentFields())
                ->visible($isOpen),
            DomainAction::make('editDetails', fn (ActorContext $actor, array $data, FarmOrder $record) => app(FarmService::class)
                ->updateOrderNotes($actor, $record, $data['notes'] ?? null, (int) $data['version']))
                ->label(__('Edit details'))->color('gray')
                ->fillForm(fn (FarmOrder $record): array => ['version' => $record->version, 'notes' => $record->notes])
                ->schema([Fields::version(), Fields::notes()])
                ->visible($isOpen),
        ];
    }

    /** @return Builder<FarmOrder> of the same farm and season: money paid to a farm stays with it */
    private static function otherOrders(FarmOrder $order): Builder
    {
        return FarmOrder::query()->where(['farm_id' => $order->farm_id, 'season_id' => $order->season_id])->whereKeyNot($order->id)->orderBy('id');
    }

    /** @return list<Action> for the table of planned installments */
    public static function ofInstallment(): array
    {
        $isOpen = fn (FarmInstallment $record): bool => $record->order->season->isOpen();

        return [
            DomainAction::make('editInstallment', fn (ActorContext $actor, array $data, FarmInstallment $record) => app(FarmService::class)->updateInstallment(
                $actor, $record, ...self::installment($data),
            ), ['invalid_money' => 'planned_amount'])
                ->label(__('Edit the installment'))->color('gray')
                ->fillForm(fn (FarmInstallment $record): array => [
                    'due_on' => $record->due_on?->toDateString(),
                    'planned_amount' => $record->planned_amount?->format(),
                    'notes' => $record->notes,
                ])
                ->schema(self::installmentFields())
                ->visible($isOpen),
            DomainAction::make('removeInstallment', fn (ActorContext $actor, array $data, FarmInstallment $record) => app(FarmService::class)->removeInstallment($actor, $record))
                ->label(__('Remove the installment'))->color('danger')
                ->requiresConfirmation()
                ->visible($isOpen),
        ];
    }

    /** @return list<Field> */
    private static function installmentFields(): array
    {
        return [
            DatePicker::make('due_on')->label(__('Due on')),
            Fields::number('planned_amount', __('Planned amount')),
            Fields::notes(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{?CarbonImmutable, ?Money, ?string} date, amount and notes
     */
    private static function installment(array $data): array
    {
        return [
            Fields::toDate($data['due_on'] ?? null),
            blank($data['planned_amount'] ?? null) ? null : Money::parsePositive((string) $data['planned_amount']),
            $data['notes'] ?? null,
        ];
    }
}
