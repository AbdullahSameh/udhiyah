<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Audit\AuditService;
use App\Domain\Finance\Exceptions\InvalidAllocationTarget;
use App\Domain\Finance\Exceptions\KeptAmountTooLarge;
use App\Domain\Finance\Exceptions\RefundTooLarge;
use App\Domain\Finance\Exceptions\ReservationNotCancelled;
use App\Domain\Reservations\Reservation;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Domain\Shared\Reason;
use App\Domain\Shared\Transactions;
use App\Support\Exceptions\InvalidValue;
use App\Support\Money;

/** Gives money back, or records that some of it is kept. Cancelling a reservation does neither by itself (D-13, D-27). */
final readonly class RefundService
{
    public function __construct(
        private AuditService $audit,
        private TransactionPoster $poster,
        private DuplicateDetector $duplicates,
        private BalanceService $balances,
    ) {}

    /** Works on an active reservation too, and at any stage of buying the cow (AC-09, AC-10). */
    public function refund(ActorContext $actor, RefundData $data, string $key, bool $acceptDuplicate = false): FinancialTransaction
    {
        $actor->assertActive();
        [$columns, $lines] = [$data->columns(), $data->lines()];

        return $this->poster->once($key, $columns, $lines, function (string $key) use ($actor, $data, $columns, $lines, $acceptDuplicate): FinancialTransaction {
            FinanceLocks::forPosting($columns, $lines)->take();
            if (! $acceptDuplicate) {
                $this->duplicates->assertNone($data);
            }
            $max = $data->reservation === null
                ? $this->balances->customerCredit($data->customerId, $data->seasonId)
                : $this->refundable($data->reservation);
            if ($data->movement->amount->exceeds($max)) {
                throw new RefundTooLarge($max->positivePart());
            }

            return $this->poster->post($actor, [...$columns, 'refund_of_tx_id' => $this->origin($data)], $lines, $key);
        });
    }

    /** What can still be given back for a reservation: paid, not refunded yet and not kept. */
    public function refundable(Reservation $reservation): Money
    {
        return $this->balances->available($reservation);
    }

    /** Only a record: no money moves. It always needs a reason, also to lower it or set it back to 0. */
    public function setKeptAmount(ActorContext $actor, Reservation $reservation, Money $amount, string $reason, int $expectedVersion): Reservation
    {
        $actor->assertActive();
        $reason = Reason::required($reason);
        if ($amount->isNegative()) {
            throw InvalidValue::money($amount->format());
        }

        return Transactions::run(function () use ($actor, $reservation, $amount, $reason, $expectedVersion): Reservation {
            FinanceLocks::in($reservation->season_id)->target($reservation)->take();
            $reservation = Reservation::query()->findOrFail($reservation->id);
            if ($reservation->version !== $expectedVersion) {
                throw new StaleVersion;
            }
            if ($reservation->isActive()) {
                throw new ReservationNotCancelled;
            }
            $netPaid = $this->balances->reservationNetPaid($reservation);
            if ($amount->exceeds($netPaid)) {
                throw new KeptAmountTooLarge($netPaid);
            }
            $old = $reservation->kept_amount;
            if ($old->equals($amount)) {
                return $reservation;
            }
            $reservation->update([
                'kept_amount' => $amount,
                'kept_reason' => $reason,
                'kept_set_at' => now(),
                'kept_set_by_user_id' => $actor->user->id,
                'version' => $reservation->version + 1,
            ]);
            $this->audit->record($actor, 'reservation.kept_amount_set', 'reservation', $reservation->id,
                ['kept_amount' => $old->piasters], ['kept_amount' => $amount->piasters], $reason);

            return $reservation->refresh();
        });
    }

    /**
     * The payment the money comes from: the given one, or the only one it can be. Null when several could be meant.
     *
     * @internal Also for CorrectionService. Call it under the locks.
     */
    public function origin(RefundData $data): ?int
    {
        $payments = FinancialTransaction::query()
            ->where(['type' => TransactionType::CustomerPayment, 'season_id' => $data->seasonId])
            ->whereDoesntHave('reversedBy')
            ->when(
                $data->reservation !== null,
                fn ($query) => $query->whereHas('activeAllocations', fn ($q) => $q->where('reservation_id', $data->reservation?->id)),
                fn ($query) => $query->where('customer_id', $data->customerId)
                    ->whereRaw("amount > (SELECT coalesce(sum(a.amount), 0) FROM payment_allocations a WHERE a.transaction_id = financial_transactions.id AND a.status = 'active')"),
            )
            ->pluck('id');

        if ($data->refundOf !== null) {
            return $payments->contains($data->refundOf->id) ? $data->refundOf->id : throw new InvalidAllocationTarget;
        }

        return $payments->count() === 1 ? $payments->first() : null;
    }
}
