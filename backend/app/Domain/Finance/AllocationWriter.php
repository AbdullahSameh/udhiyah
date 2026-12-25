<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\Exceptions\InvalidAllocationTarget;
use App\Domain\Reservations\Exceptions\ReservationNotActive;
use App\Domain\Reservations\Reservation;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\Exceptions\SeasonMismatch;
use App\Support\Exceptions\InvalidValue;

/** Puts money of a transaction on what it is for. The caller holds the locks; the database checks the total. */
final class AllocationWriter
{
    /**
     * @param  list<AllocationLine>  $lines
     * @param  list<int>  $cancelledAllowed  reservations that may get money although they are cancelled
     * @return list<PaymentAllocation>
     */
    public function write(ActorContext $actor, FinancialTransaction $tx, array $lines, array $cancelledAllowed = []): array
    {
        return array_map(function (AllocationLine $line) use ($actor, $tx, $cancelledAllowed): PaymentAllocation {
            $this->assertTarget($tx, $line->target, $cancelledAllowed);
            if ($line->amount->isZero() || $line->amount->isNegative()) {
                throw InvalidValue::money($line->amount->format());
            }

            return $tx->allocations()->create([
                'season_id' => $tx->season_id,
                $line->column() => $line->target->id,
                'amount' => $line->amount,
                'created_by_user_id' => $actor->user->id,
            ])->refresh();
        }, $lines);
    }

    /** @param list<int> $cancelledAllowed */
    private function assertTarget(FinancialTransaction $tx, Reservation|FarmOrder|FarmInstallment $target, array $cancelledAllowed): void
    {
        if ($target->season_id !== $tx->season_id) {
            throw new SeasonMismatch;
        }
        $fits = match (true) {
            $target instanceof Reservation => $tx->customer_id !== null,
            $target instanceof FarmOrder => $tx->farm_id === $target->farm_id,
            $target instanceof FarmInstallment => $tx->farm_id === $target->order->farm_id,
        };
        if (! $fits) {
            throw new InvalidAllocationTarget;
        }

        // Read again: it may have been cancelled before the lock was taken (A-24). A refund may leave a cancelled one.
        if ($target instanceof Reservation && $tx->type === TransactionType::CustomerPayment && ! in_array($target->id, $cancelledAllowed, true)
            && ! Reservation::query()->findOrFail($target->id)->isActive()) {
            throw new ReservationNotActive;
        }
    }
}
