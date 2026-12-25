<?php

declare(strict_types=1);

namespace App\Filament\Resources\Transactions\Schemas;

use App\Domain\Customers\Customer;
use App\Domain\Farms\Farm;
use App\Domain\Finance\CustomerPaymentData;
use App\Domain\Finance\FarmPaymentData;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\OtherOutflowData;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Finance\RefundData;
use App\Domain\Finance\TransactionType;
use App\Domain\Finance\TransferData;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Domain\Shared\BusinessDate;
use App\Filament\Support\Fields;
use App\Filament\Support\MoneyFields;
use App\Filament\Support\Show;
use App\Support\Text;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;

/** What is typed for each type of transaction, for a new one and for correcting one. */
final class TransactionForm
{
    /** @return list<Component> */
    public static function fields(TransactionType $type, bool $isCorrection = false, bool $seasonIsKnown = false): array
    {
        $season = $isCorrection || $seasonIsKnown ? Hidden::make('season_id') : Fields::season()->live();
        $isTransfer = $type === TransactionType::Transfer;

        return [
            MoneyFields::operationKey(),
            Grid::make(2)->components([
                $season,
                ...match ($type) {
                    TransactionType::CustomerPayment => [Fields::customer()->label(__('Paid by'))->required()->live()],
                    TransactionType::FarmPayment => [Fields::farm()->required()->live()],
                    TransactionType::OtherOutflow => [self::category(), TextInput::make('payee')->label(__('Paid to'))->maxLength(OtherOutflowData::MAX_PAYEE)],
                    default => [],
                },
                MoneyFields::amount(),
                MoneyFields::account(label: $isTransfer ? __('From account') : null),
                $isTransfer ? MoneyFields::account('to_account_id', __('To account')) : MoneyFields::method(),
                MoneyFields::date(),
                MoneyFields::externalRef(),
                ...match ($type) {
                    TransactionType::CustomerPayment => [
                        TextInput::make('paid_by_note')->label(__('Who handed it over'))->maxLength(CustomerPaymentData::MAX_PAID_BY)
                            ->helperText(__('Leave it empty when the customer paid.')),
                        self::lines(MoneyFields::reservation(fn (Get $get) => $get('../../season_id'), fn (Get $get) => $get('../../customer_id')))
                            ->addActionLabel(__('Add a reservation'))
                            ->helperText(__('What is on no reservation stays as credit of the customer in this season.')),
                    ],
                    TransactionType::FarmPayment => [
                        self::lines(MoneyFields::farmTarget(fn (Get $get) => $get('../../season_id'), fn (Get $get) => $get('../../farm_id')))
                            ->addActionLabel(__('Add an order or installment'))
                            ->helperText(__('What is on no order is shown beside the orders of the farm until you put it on one.')),
                    ],
                    default => [self::purpose()->required(! $isTransfer)],
                },
                // A correction keeps the receipts of the original.
                ...($isCorrection || $isTransfer ? [] : [MoneyFields::acceptDuplicate()]),
                ...($isCorrection ? [] : MoneyFields::receipt()),
            ]),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function customerPayment(array $data): CustomerPaymentData
    {
        return new CustomerPaymentData(
            self::season($data),
            Customer::query()->findOrFail($data['customer_id']),
            MoneyFields::toMovement($data),
            MoneyFields::toLines($data),
            $data['paid_by_note'] ?? null,
        );
    }

    /** @param array<string, mixed> $data */
    public static function farmPayment(array $data): FarmPaymentData
    {
        return new FarmPaymentData(
            self::season($data),
            Farm::query()->findOrFail($data['farm_id']),
            MoneyFields::toMovement($data),
            MoneyFields::toLines($data),
        );
    }

    /** @param array<string, mixed> $data */
    public static function expense(array $data): OtherOutflowData
    {
        return new OtherOutflowData(self::season($data), OutflowCategory::from($data['category']), MoneyFields::toMovement($data), $data['purpose'], $data['payee'] ?? null);
    }

    /** @param array<string, mixed> $data */
    public static function transfer(array $data): TransferData
    {
        return new TransferData(self::season($data), MoneyFields::toMovement($data), FinancialAccount::query()->findOrFail($data['to_account_id']), $data['purpose'] ?? null);
    }

    /**
     * A new form on the page of a record that already answers some of it.
     *
     * @param  array<string, mixed>  $known
     * @return array<string, mixed>
     */
    public static function filled(array $known): array
    {
        return [
            'operation_key' => MoneyFields::newKey(),
            'season_id' => Fields::openSeasonId(),
            'occurred_on' => BusinessDate::today()->toDateString(),
            ...$known,
        ];
    }

    /**
     * A form filled with the transaction as it is now.
     *
     * @return array<string, mixed>
     */
    public static function state(FinancialTransaction $tx): array
    {
        $allocations = $tx->activeAllocations()->orderBy('id')->get();
        // One record that got everything keeps getting everything, also when the amount is what was wrong.
        $allOnOne = $allocations->count() === 1 && $tx->unallocated()->isZero();

        return [
            'operation_key' => MoneyFields::newKey(),
            'season_id' => $tx->season_id,
            'customer_id' => $tx->customer_id,
            'farm_id' => $tx->farm_id,
            'category' => $tx->outflow_category?->value,
            'payee' => $tx->payee_text,
            'amount' => $tx->amount->format(),
            'account_id' => $tx->account_id,
            'to_account_id' => $tx->to_account_id,
            'method' => $tx->method?->value,
            'occurred_on' => $tx->occurred_on->toDateString(),
            'external_ref' => $tx->external_ref,
            'paid_by_note' => $tx->paid_by_note,
            'purpose' => $tx->reason,
            'allocations' => $allocations->map(function (PaymentAllocation $a) use ($allOnOne): array {
                $target = $a->target();

                return [
                    ...($target instanceof Reservation ? ['reservation_id' => $target->id] : ['target' => MoneyFields::targetKey($target)]),
                    'amount' => $allOnOne ? null : $a->amount->format(),
                ];
            })->all(),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function correctionOf(FinancialTransaction $tx, array $data): CustomerPaymentData|FarmPaymentData|OtherOutflowData|TransferData|RefundData|null
    {
        return match ($tx->type) {
            TransactionType::CustomerPayment => self::customerPayment($data),
            TransactionType::FarmPayment => self::farmPayment($data),
            TransactionType::OtherOutflow => self::expense($data),
            TransactionType::Transfer => self::transfer($data),
            TransactionType::CustomerRefund => self::refundLike($tx, $data),
            TransactionType::Reversal => null,
        };
    }

    /**
     * Whose money was refunded stays the same.
     *
     * @param  array<string, mixed>  $data
     */
    private static function refundLike(FinancialTransaction $tx, array $data): RefundData
    {
        $reservation = $tx->activeAllocations()->with('reservation')->first()?->reservation;

        return $reservation === null
            ? RefundData::forCredit($tx->season, $tx->customer ?? throw new \LogicException("Refund {$tx->id} has no customer."), MoneyFields::toMovement($data), $data['purpose'])
            : RefundData::forReservation($reservation, MoneyFields::toMovement($data), $data['purpose']);
    }

    /** @param array<string, mixed> $data */
    private static function season(array $data): Season
    {
        return Season::query()->findOrFail($data['season_id']);
    }

    private static function category(): Select
    {
        return Select::make('category')->label(__('Kind of expense'))->required()->options(fn (): array => collect(OutflowCategory::cases())
            ->mapWithKeys(fn (OutflowCategory $category) => [$category->value => Show::outflowCategory($category)])->all());
    }

    /** Not called "reason": in a correction that is why the correction is made. */
    private static function purpose(): Textarea
    {
        return Textarea::make('purpose')->label(__('What it was for'))->rows(2)->maxLength(Text::MAX_NOTES)->columnSpanFull();
    }

    private static function lines(Select $target): Repeater
    {
        return Repeater::make('allocations')->label(__('What it pays for'))->columnSpanFull()->columns(2)
            ->defaultItems(0)->reorderable(false)
            ->schema([$target->required(), MoneyFields::amount()->required(false)->placeholder(__('All that is left of it'))]);
    }
}
