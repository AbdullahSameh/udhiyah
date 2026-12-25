<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reservations\Actions;

use App\Domain\Finance\AllocationService;
use App\Domain\Finance\BalanceService;
use App\Domain\Finance\RefundData;
use App\Domain\Finance\RefundService;
use App\Domain\Finance\ReservationBalance;
use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationService;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\Reservations\Schemas\ReservationForm;
use App\Filament\Resources\Transactions\Actions\TransactionActions;
use App\Filament\Resources\Transactions\Schemas\TransactionForm;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use App\Filament\Support\MoneyFields;
use App\Support\Money;
use App\Support\ShareFraction;
use Filament\Actions\Action;

class ReservationActions
{
    /**
     * For the page of one reservation: whether there is money to give back or move takes a query.
     *
     * @return list<Action>
     */
    public static function money(): array
    {
        $balance = fn (Reservation $record): ReservationBalance => app(BalanceService::class)->reservation($record);
        $hasMoney = fn (Reservation $record): bool => $record->season->isOpen() && ! app(BalanceService::class)->available($record)->isZero();

        return [
            self::recordPayment(),
            TransactionActions::refund('refund', fn (Reservation $record, array $data) => RefundData::forReservation($record, MoneyFields::toMovement($data), $data['purpose']), seasonIsKnown: true)
                ->label(__('Refund'))
                ->fillForm(fn (Reservation $record): array => TransactionForm::filled([
                    'season_id' => $record->season_id,
                    // A refund of an amount that is still owed is a decision, so it isn't filled in.
                    'amount' => $balance($record)->overpaid()?->isZero() === false ? $balance($record)->overpaid()->format() : null,
                ]))
                ->visible($hasMoney),
            DomainAction::make('moveMoney', fn (ActorContext $actor, array $data, Reservation $record) => app(AllocationService::class)->moveMoney(
                $actor, $record, Reservation::query()->findOrFail($data['reservation_id']), Money::parsePositive((string) $data['amount']), $data['reason'],
            ), ['money_already_used' => 'amount', 'invalid_allocation_target' => 'reservation_id', 'reservation_not_active' => 'reservation_id'])
                ->label(__('Move money to another reservation'))->color('gray')
                ->fillForm(fn (Reservation $record): array => ['amount' => $balance($record)->movable()->format()])
                ->schema([
                    MoneyFields::reservation(fn (Reservation $record) => $record->season_id, fn (Reservation $record) => $record->customer_id)->required()
                        ->disableOptionWhen(fn (mixed $value, Reservation $record): bool => (int) $value === $record->id),
                    MoneyFields::amount(),
                    Fields::reason(),
                ])
                ->visible($hasMoney),
            DomainAction::make('setKeptAmount', fn (ActorContext $actor, array $data, Reservation $record) => app(RefundService::class)->setKeptAmount(
                $actor, $record, Money::parseNonNegative((string) $data['amount']), $data['reason'], (int) $data['version'],
            ), MoneyFields::ERRORS)
                ->label(__('Set the amount kept'))->color('gray')
                ->modalDescription(__('For costs that are not given back after the cancellation. No money moves.'))
                ->fillForm(fn (Reservation $record): array => ['version' => $record->version, 'amount' => $record->kept_amount->isZero() ? null : $record->kept_amount->format()])
                ->schema([Fields::version(), MoneyFields::amount(zeroAllowed: true), Fields::reason()])
                ->visible(fn (Reservation $record): bool => ! $record->isActive() && $record->season->isOpen() && ! app(BalanceService::class)->reservationNetPaid($record)->isZero()),
        ];
    }

    public static function recordPayment(): Action
    {
        return TransactionActions::customerPayment('recordPayment', seasonIsKnown: true)
            ->fillForm(fn (Reservation $record): array => TransactionForm::filled([
                'season_id' => $record->season_id,
                'customer_id' => $record->customer_id,
                'allocations' => [['reservation_id' => $record->id]],
            ]))
            ->visible(fn (Reservation $record): bool => $record->isActive() && $record->season->isOpen());
    }

    /** @return list<Action> */
    public static function change(): array
    {
        $canChange = fn (Reservation $record): bool => $record->isActive() && $record->season->isOpen();

        return [
            DomainAction::make('changeShare', fn (ActorContext $actor, array $data, Reservation $record) => app(ReservationService::class)->changeShare(
                $actor, $record, ShareFraction::parse($data['share']), $data['reason'],
            ), ['group_capacity_exceeded' => 'share', 'invalid_share' => 'share'])
                ->label(__('Change share'))
                ->fillForm(fn (Reservation $record): array => ['share' => (string) $record->share()])
                ->schema([Fields::share(), Fields::reason()])
                ->visible($canChange),
            DomainAction::make('cancel', fn (ActorContext $actor, array $data, Reservation $record) => app(ReservationService::class)->cancel($actor, $record, $data['reason']))
                ->label(__('Cancel reservation'))
                ->color('danger')
                ->modalDescription(__('The place in the group becomes free and the customer owes nothing for this reservation. This cannot be undone.'))
                ->schema([Fields::reason()])
                ->visible($canChange),
            DomainAction::make('editDetails', fn (ActorContext $actor, array $data, Reservation $record) => app(ReservationService::class)->updateDetails(
                $actor, $record, $data['beneficiary_name'] ?? null, $data['notes'] ?? null, (int) $data['version'],
            ))
                ->label(__('Edit details'))->color('gray')
                ->fillForm(fn (Reservation $record): array => ['version' => $record->version, 'beneficiary_name' => $record->beneficiary_name, 'notes' => $record->notes])
                ->schema([Fields::version(), ReservationForm::beneficiary(), Fields::notes()])
                ->visible(fn (Reservation $record): bool => $record->season->isOpen()),
        ];
    }
}
