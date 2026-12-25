<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Finance\Exceptions\MoneyAlreadyUsed;
use App\Domain\Reservations\Reservation;

/** Money can't be used twice. Call it after a change that takes money away, inside the transaction and under the locks. */
final readonly class MoneyGuard
{
    public function __construct(private BalanceService $balances) {}

    /**
     * What was paid still covers what was refunded and what is kept.
     *
     * @param  list<int>  $ids
     */
    public function assertReservations(array $ids): void
    {
        $netPaid = $this->balances->netPaidByReservation($ids);
        foreach (Reservation::query()->whereIn('id', $ids)->get(['id', 'kept_amount']) as $reservation) {
            if ($reservation->kept_amount->exceeds($netPaid[$reservation->id])) {
                throw new MoneyAlreadyUsed;
            }
        }
    }

    /** The customer's credit was already refunded or put on a reservation when this fails. */
    public function assertCredit(?int $customerId, int $seasonId): void
    {
        if ($customerId !== null && $this->balances->customerCredit($customerId, $seasonId)->isNegative()) {
            throw new MoneyAlreadyUsed;
        }
    }
}
