<?php

declare(strict_types=1);

namespace App\Filament\Resources\Transactions\Actions;

use App\Domain\Finance\AllocationLine;
use App\Domain\Finance\AllocationService;
use App\Domain\Finance\CorrectionService;
use App\Domain\Finance\Exceptions\CannotReverseReversal;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Finance\PaymentService;
use App\Domain\Finance\ReceiptService;
use App\Domain\Finance\RefundData;
use App\Domain\Finance\RefundService;
use App\Domain\Finance\TransactionType;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonStatus;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\Transactions\Schemas\TransactionForm;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use App\Filament\Support\MoneyFields;
use App\Support\Money;
use Closure;
use Filament\Actions\Action;
use Filament\Support\Enums\Width;

final class TransactionActions
{
    /** @return list<Action> */
    public static function record(): array
    {
        return [
            self::customerPayment('recordCustomerPayment')->label(__('Record a customer payment')),
            self::farmPayment()->label(__('Pay a farm')),
            self::recording('recordExpense', TransactionType::OtherOutflow, fn (ActorContext $actor, array $data) => app(PaymentService::class)
                ->postOtherOutflow($actor, TransactionForm::expense($data), $data['operation_key'], (bool) ($data['accept_duplicate'] ?? false)))
                ->label(__('Record an expense'))->color('gray'),
            self::recording('transfer', TransactionType::Transfer, fn (ActorContext $actor, array $data) => app(PaymentService::class)
                ->postTransfer($actor, TransactionForm::transfer($data), $data['operation_key']))
                ->label(__('Transfer between accounts'))->color('gray'),
        ];
    }

    /** @param bool $seasonIsKnown on the page of a reservation */
    public static function customerPayment(string $name, bool $seasonIsKnown = false): Action
    {
        return self::recording($name, TransactionType::CustomerPayment, fn (ActorContext $actor, array $data) => app(PaymentService::class)
            ->postCustomerPayment($actor, TransactionForm::customerPayment($data), $data['operation_key'], (bool) ($data['accept_duplicate'] ?? false)), $seasonIsKnown)
            ->label(__('Record a payment'));
    }

    /** @param bool $seasonIsKnown on the page of a farm order */
    public static function farmPayment(bool $seasonIsKnown = false): Action
    {
        return self::recording('payFarm', TransactionType::FarmPayment, fn (ActorContext $actor, array $data) => app(PaymentService::class)
            ->postFarmPayment($actor, TransactionForm::farmPayment($data), $data['operation_key'], (bool) ($data['accept_duplicate'] ?? false)), $seasonIsKnown)
            ->label(__('Pay this farm'));
    }

    /** @param Closure(mixed, array<string, mixed>): RefundData $refund gets the record of the page and the form */
    public static function refund(string $name, Closure $refund, bool $seasonIsKnown = false): Action
    {
        return self::recording($name, TransactionType::CustomerRefund, fn (ActorContext $actor, array $data, mixed $record) => app(RefundService::class)
            ->refund($actor, $refund($record, $data), $data['operation_key'], (bool) ($data['accept_duplicate'] ?? false)), $seasonIsKnown)
            ->color('gray');
    }

    /**
     * Each is hidden when the domain would refuse it.
     *
     * @return list<Action>
     */
    public static function change(): array
    {
        $canCorrect = fn (FinancialTransaction $record): bool => $record->isReversible() && $record->season->isOpen();

        return [
            DomainAction::make('allocate', fn (ActorContext $actor, array $data, FinancialTransaction $record) => app(AllocationService::class)->allocate(
                $actor, $record, new AllocationLine(MoneyFields::toTarget($data), Money::parsePositive((string) $data['amount'])),
            ), [
                'allocation_exceeds_payment' => 'amount',
            ])
                ->label(__('Put it on a reservation or order'))
                ->fillForm(fn (FinancialTransaction $record): array => ['amount' => $record->unallocated()->format()])
                ->schema([
                    MoneyFields::reservation(fn (FinancialTransaction $record) => $record->season_id, fn (FinancialTransaction $record) => $record->customer_id)
                        ->required()->visible(fn (FinancialTransaction $record): bool => $record->type === TransactionType::CustomerPayment),
                    MoneyFields::farmTarget(fn (FinancialTransaction $record) => $record->season_id, fn (FinancialTransaction $record) => $record->farm_id)
                        ->required()->visible(fn (FinancialTransaction $record): bool => $record->type === TransactionType::FarmPayment),
                    MoneyFields::amount(),
                ])
                ->visible(fn (FinancialTransaction $record): bool => self::canAllocate($record) && ! $record->unallocated()->isZero()),
            DomainAction::make('attachReceipt', fn (ActorContext $actor, array $data, FinancialTransaction $record) => app(ReceiptService::class)
                ->attach($actor, $record, $data['receipt']->getRealPath(), (bool) ($data['accept_same_receipt'] ?? false)), MoneyFields::ERRORS)
                ->label(__('Attach a receipt'))->color('gray')
                ->schema(MoneyFields::receipt(required: true))
                ->visible(fn (FinancialTransaction $record): bool => $record->season->isOpen()),
            DomainAction::make('correct', fn (ActorContext $actor, array $data, FinancialTransaction $record) => app(CorrectionService::class)->correct(
                $actor, $record, TransactionForm::correctionOf($record, $data) ?? throw new CannotReverseReversal, $data['reason'], $data['operation_key'],
            ), MoneyFields::ERRORS)
                ->label(__('Correct'))->color('gray')
                ->modalWidth(Width::FourExtraLarge)
                ->modalDescription(__('The wrong transaction is reversed and a new one takes its place. Both stay in the list.'))
                ->fillForm(TransactionForm::state(...))
                ->schema(fn (FinancialTransaction $record): array => [...TransactionForm::fields($record->type, isCorrection: true), Fields::reason()])
                ->visible($canCorrect),
            DomainAction::make('reverse', fn (ActorContext $actor, array $data, FinancialTransaction $record) => app(CorrectionService::class)
                ->reverse($actor, $record, $data['reason'], $data['operation_key']))
                ->label(__('Reverse'))->color('danger')
                ->modalDescription(__('For money that never moved. A second transaction cancels this one, and it cannot be undone. If the money really was given back to a customer, record a refund instead.'))
                ->schema([MoneyFields::operationKey(), Fields::reason()])
                ->visible($canCorrect),
        ];
    }

    public static function voidAllocation(): Action
    {
        return DomainAction::make('voidAllocation', fn (ActorContext $actor, array $data, PaymentAllocation $record) => app(AllocationService::class)->void($actor, $record, $data['reason']))
            ->label(__('Take the money off'))->color('danger')
            ->modalDescription(__('The money stays recorded and can be put on something else.'))
            ->schema([Fields::reason()])
            ->visible(fn (PaymentAllocation $record): bool => $record->isActive() && self::canAllocate($record->transaction));
    }

    private static function canAllocate(FinancialTransaction $tx): bool
    {
        return $tx->season->isOpen() && app(AllocationService::class)->isChangeable($tx);
    }

    /** @param Closure(ActorContext, array<string, mixed>, mixed): FinancialTransaction $post */
    private static function recording(string $name, TransactionType $type, Closure $post, bool $seasonIsKnown = false): Action
    {
        return DomainAction::make($name, fn (ActorContext $actor, array $data, mixed $record) => app(ReceiptService::class)->postWithReceipt(
            fn () => $post($actor, $data, $record),
            $actor,
            isset($data['receipt']) ? $data['receipt']->getRealPath() : null,
            (bool) ($data['accept_same_receipt'] ?? false),
        ), MoneyFields::ERRORS)
            ->modalWidth(Width::FourExtraLarge)
            ->schema(TransactionForm::fields($type, seasonIsKnown: $seasonIsKnown))
            ->visible(fn (): bool => Season::query()->where('status', SeasonStatus::Open)->exists());
    }
}
