<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Domain\Customers\Customer;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\AllocationLine;
use App\Domain\Finance\Exceptions\AllocationExceedsPayment;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\Movement;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Finance\ReceiptService;
use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationStatus;
use App\Domain\Shared\BusinessDate;
use App\Support\Exceptions\InvalidValue;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Str;
use Livewire\Component;

/** The fields of every form that records money. */
final class MoneyFields
{
    /** The field each refusal of the domain belongs to. */
    public const array ERRORS = [
        'invalid_money' => 'amount',
        'account_inactive' => 'account_id',
        'transfer_to_same_account' => 'to_account_id',
        'invalid_transaction_date' => 'occurred_on',
        'allocation_exceeds_payment' => 'allocations',
        'invalid_allocation_target' => 'allocations',
        'possible_duplicate' => 'accept_duplicate',
        'receipt_already_used' => 'accept_same_receipt',
        'invalid_receipt_file' => 'receipt',
        'refund_too_large' => 'amount',
        'kept_amount_too_large' => 'amount',
    ];

    private const string INSTALLMENT = 'installment';

    private const string ORDER = 'order';

    public static function amount(string $name = 'amount', ?string $label = null, bool $zeroAllowed = false): TextInput
    {
        return Fields::number($name, $label ?? __('Amount'))->required()
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($zeroAllowed): void {
                try {
                    $zeroAllowed ? Money::parseNonNegative((string) $value) : Money::parsePositive((string) $value);
                } catch (InvalidValue $e) {
                    $fail($e->userMessage());
                }
            });
    }

    /** An inactive account takes no new money, so it isn't offered. */
    public static function account(string $name = 'account_id', ?string $label = null): Select
    {
        return Select::make($name)->label($label ?? __('Account'))->required()
            ->options(fn (): array => FinancialAccount::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all());
    }

    public static function method(): Select
    {
        return Select::make('method')->label(__('Payment method'))->required()->options(Show::paymentMethods(...));
    }

    public static function date(string $name = 'occurred_on', ?string $label = null): DatePicker
    {
        return DatePicker::make($name)->label($label ?? __('Date'))->required()
            ->default(fn (): string => BusinessDate::today()->toDateString())
            ->maxDate(fn (): string => BusinessDate::today()->toDateString());
    }

    public static function externalRef(): TextInput
    {
        return TextInput::make('external_ref')->label(__('Number on the receipt'))->maxLength(Movement::MAX_EXTERNAL_REF);
    }

    /** New for every window, so sending one window twice saves once. */
    public static function operationKey(): Hidden
    {
        return Hidden::make('operation_key')->default(self::newKey(...))->required();
    }

    public static function newKey(): string
    {
        return (string) Str::uuid();
    }

    public static function acceptDuplicate(): Checkbox
    {
        return self::confirmation('accept_duplicate', __('This is another payment, save it too'));
    }

    /** @return list<Field> */
    public static function receipt(bool $required = false): array
    {
        return [
            FileUpload::make('receipt')->label(__('Receipt (photo or PDF)'))->required($required)->columnSpanFull()
                ->storeFiles(false)
                ->acceptedFileTypes(array_keys(ReceiptService::TYPES))
                ->maxSize(intdiv(ReceiptService::MAX_BYTES, 1024)),
            self::confirmation('accept_same_receipt', __('Use the same receipt here too')),
        ];
    }

    /**
     * A reservation of the season. The customer's own come first; anyone else's can be searched (AC-18).
     *
     * @param  Closure  $seasonId  gets Filament's usual injected values
     * @param  Closure  $customerId  the same
     */
    public static function reservation(Closure $seasonId, Closure $customerId): Select
    {
        $inSeason = fn (Select $component) => Reservation::query()->with('customer')->where('season_id', $component->evaluate($seasonId))->orderBy('id');
        $label = fn (Reservation $r): string => Show::join($r->reference, $r->customer->name, $r->beneficiary_name, Show::share($r->share()));
        $labels = fn ($query): array => $query->get()->mapWithKeys(fn (Reservation $r) => [$r->id => $label($r)])->all();

        return Select::make('reservation_id')->label(__('Reservation'))->searchable()
            ->searchPrompt(fn (): string => __('Name, number or reference'))
            ->options(fn (Select $component): array => $labels($inSeason($component)
                ->where('status', ReservationStatus::Active)->where('customer_id', $component->evaluate($customerId))))
            ->getSearchResultsUsing(function (string $search, Select $component) use ($inSeason, $labels): array {
                $reservation = Reservation::findByReference($search);
                $query = $inSeason($component)->where('status', ReservationStatus::Active)->limit(20);

                return $labels($reservation === null
                    ? $query->whereIn('customer_id', Customer::query()->matching($search)->select('id'))
                    : $query->whereKey($reservation->id));
            })
            // Also a cancelled one: a correction may leave money where it already was.
            ->getOptionLabelUsing(function (mixed $value, Select $component) use ($inSeason, $label): ?string {
                $reservation = $inSeason($component)->find($value);

                return $reservation === null ? null : $label($reservation);
            });
    }

    /**
     * An order of the farm in the season, or an installment of one.
     *
     * @param  Closure  $seasonId  gets Filament's usual injected values
     * @param  Closure  $farmId  the same
     */
    public static function farmTarget(Closure $seasonId, Closure $farmId): Select
    {
        return Select::make('target')->label(__('Order or installment'))
            ->options(fn (Select $component): array => FarmOrder::query()
                ->where(['season_id' => $component->evaluate($seasonId), 'farm_id' => $component->evaluate($farmId)])
                ->with(['installments' => fn ($query) => $query->orderBy('seq')])->orderBy('id')->get()
                ->flatMap(fn (FarmOrder $order): array => [
                    self::targetKey($order) => $order->reference,
                    ...$order->installments->mapWithKeys(fn (FarmInstallment $i) => [self::targetKey($i) => Show::join(
                        $order->reference,
                        __('Installment :number', ['number' => $i->seq]),
                        $i->due_on?->toDateString(),
                        $i->planned_amount === null ? null : Show::money($i->planned_amount),
                    )])->all(),
                ])->all());
    }

    /**
     * The lines of a payment. One without an amount takes what the others leave of it.
     *
     * @param  array<string, mixed>  $data
     * @return list<AllocationLine>
     */
    public static function toLines(array $data): array
    {
        $rows = array_values($data['allocations'] ?? []);
        $typed = array_map(fn (array $row) => self::tryAmount($row['amount'] ?? null), $rows);
        $rest = Money::parsePositive((string) $data['amount'])->minus(Money::sum(array_filter($typed)));
        $lines = [];
        foreach ($rows as $index => $row) {
            if ($typed[$index] === null && ($rest->isZero() || $rest->isNegative())) {
                throw new AllocationExceedsPayment;
            }
            $lines[] = new AllocationLine(self::toTarget($row), $typed[$index] ?? $rest);
            $rest = $typed[$index] === null ? Money::zero() : $rest;
        }

        return $lines;
    }

    public static function targetKey(FarmOrder|FarmInstallment $target): string
    {
        return ($target instanceof FarmOrder ? self::ORDER : self::INSTALLMENT).":{$target->id}";
    }

    /** @param array<string, mixed> $data what a reservation() or farmTarget() field holds */
    public static function toTarget(array $data): Reservation|FarmOrder|FarmInstallment
    {
        [$kind, $id] = isset($data['reservation_id']) ? ['', $data['reservation_id']] : explode(':', (string) $data['target'], 2);

        return match ($kind) {
            self::ORDER => FarmOrder::query()->findOrFail((int) $id),
            self::INSTALLMENT => FarmInstallment::query()->findOrFail((int) $id),
            default => Reservation::query()->findOrFail((int) $id),
        };
    }

    /** @param array<string, mixed> $data */
    public static function toMovement(array $data): Movement
    {
        return new Movement(
            Money::parsePositive((string) $data['amount']),
            FinancialAccount::query()->findOrFail($data['account_id']),
            isset($data['method']) ? PaymentMethod::from($data['method']) : null,
            CarbonImmutable::parse($data['occurred_on']),
            $data['external_ref'] ?? null,
        );
    }

    private static function tryAmount(mixed $input): ?Money
    {
        return blank($input) ? null : Money::parsePositive((string) $input);
    }

    /** Only appears with the question it answers, and stays once it is ticked. */
    private static function confirmation(string $name, string $label): Checkbox
    {
        return Checkbox::make($name)->label($label)->columnSpanFull()
            ->visible(fn (Checkbox $component, Component $livewire): bool => $component->getRawState() === true
                || $livewire->getErrorBag()->has($component->getStatePath()));
    }
}
