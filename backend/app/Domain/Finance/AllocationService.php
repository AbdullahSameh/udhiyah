<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Audit\AuditService;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\Exceptions\AllocationExceedsPayment;
use App\Domain\Finance\Exceptions\AllocationsFixed;
use App\Domain\Finance\Exceptions\InvalidAllocationTarget;
use App\Domain\Finance\Exceptions\MoneyAlreadyUsed;
use App\Domain\Reservations\Reservation;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\Exceptions\ConcurrentModification;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Domain\Shared\Reason;
use App\Domain\Shared\Transactions;
use App\Support\Exceptions\InvalidValue;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;

/** Changes what a payment is for. The payment itself, and every account balance, stay as they are. */
final readonly class AllocationService
{
    private const array CHANGEABLE = [TransactionType::CustomerPayment, TransactionType::FarmPayment];

    public function __construct(
        private AuditService $audit,
        private AllocationWriter $writer,
        private BalanceService $balances,
        private MoneyGuard $guard,
    ) {}

    /** Only what came from a customer or went to a farm has allocations of its own; those of a refund follow the refund. */
    public function isChangeable(FinancialTransaction $tx): bool
    {
        return in_array($tx->type, self::CHANGEABLE, true) && ! $tx->isReversed();
    }

    /** Puts money of a payment that isn't allocated yet on a reservation, order or installment. */
    public function allocate(ActorContext $actor, FinancialTransaction $tx, AllocationLine $line): PaymentAllocation
    {
        $actor->assertActive();

        return Transactions::run(function () use ($actor, $tx, $line): PaymentAllocation {
            FinanceLocks::in($tx->season_id)->transaction($tx)->target($line->target)->take();
            $this->assertChangeable($tx);
            [$allocation] = $this->writer->write($actor, $tx, [$line]);
            $this->guard->assertCredit($tx->customer_id, $tx->season_id);
            $this->audit->record($actor, 'allocation.created', 'financial_transaction', $tx->id, after: self::facts($line));

            return $allocation;
        });
    }

    /** The money goes back to the customer's credit or to the farm's unallocated money. */
    public function void(ActorContext $actor, PaymentAllocation $allocation, string $reason): PaymentAllocation
    {
        $actor->assertActive();
        $reason = Reason::required($reason);

        return Transactions::run(function () use ($actor, $allocation, $reason): PaymentAllocation {
            $tx = $allocation->transaction;
            FinanceLocks::in($allocation->season_id)->transaction($tx)->allocation($allocation)->take();
            $this->assertChangeable($tx);
            $allocation = PaymentAllocation::query()->findOrFail($allocation->id);
            if (! $allocation->isActive()) {
                throw new StaleVersion;
            }
            $this->end($actor, $allocation, $reason);
            $this->guard->assertReservations(array_filter([$allocation->reservation_id]));
            $this->audit->record($actor, 'allocation.voided', 'financial_transaction', $tx->id,
                self::facts(new AllocationLine($allocation->target(), $allocation->amount)), reason: $reason);

            return $allocation;
        });
    }

    /**
     * Takes the newest money of $from first. Works from a cancelled reservation or an overpaid order (AC-08, AC-53).
     *
     * @return list<PaymentAllocation> the new allocations on $to
     */
    public function moveMoney(
        ActorContext $actor,
        Reservation|FarmOrder $from,
        Reservation|FarmOrder $to,
        Money $amount,
        string $reason,
    ): array {
        $actor->assertActive();
        $reason = Reason::required($reason);
        if ($amount->isZero() || $amount->isNegative()) {
            throw InvalidValue::money($amount->format());
        }
        if ($from::class !== $to::class || $from->is($to)) {
            throw new InvalidAllocationTarget;
        }

        return Transactions::run(function () use ($actor, $from, $to, $amount, $reason): array {
            $sources = $this->movable($from);
            $locks = FinanceLocks::in($from->season_id)->target($from)->target($to);
            $sources->each(fn (PaymentAllocation $a) => $locks->transaction($a->transaction));
            $locks->take();
            if ($this->movable($from)->modelKeys() !== $sources->modelKeys()) {
                throw new ConcurrentModification; // changed before the locks were taken
            }
            $this->assertAvailable($from, $sources, $amount);

            $moved = [];
            $left = $amount;
            foreach ($sources as $source) {
                if ($left->isZero()) {
                    break;
                }
                $part = $source->amount->exceeds($left) ? $left : $source->amount;
                $this->end($actor, $source, $reason);
                array_push($moved, ...$this->writer->write($actor, $source->transaction, [new AllocationLine($to, $part)]));
                $rest = $source->amount->minus($part);
                if (! $rest->isZero()) {
                    $this->writer->write($actor, $source->transaction, [new AllocationLine($source->target(), $rest)], cancelledAllowed: [$from->id]);
                }
                $left = $left->minus($part);
            }
            $type = $from instanceof Reservation ? 'reservation' : 'farm_order';
            $this->audit->record($actor, 'allocation.moved', $type, $from->id, after: ["to_{$type}_id" => $to->id, 'amount' => $amount->piasters], reason: $reason);

            return $moved;
        });
    }

    /**
     * The payments' money on a reservation, or on an order and its installments, newest first.
     *
     * @return Collection<int, PaymentAllocation>
     */
    private function movable(Reservation|FarmOrder $from): Collection
    {
        return PaymentAllocation::query()
            ->where('status', AllocationStatus::Active)
            ->forTarget($from)
            ->whereHas('transaction', fn ($query) => $query->whereIn('type', self::CHANGEABLE)->whereDoesntHave('reversedBy'))
            ->with(['transaction', 'reservation', 'farmOrder', 'installment.order'])
            ->orderByDesc('id')
            ->get();
    }

    /** @param Collection<int, PaymentAllocation> $sources */
    private function assertAvailable(Reservation|FarmOrder $from, Collection $sources, Money $amount): void
    {
        if ($from instanceof Reservation) {
            // Refunded and kept money is gone although the payment is still allocated here.
            if ($amount->exceeds($this->balances->available($from))) {
                throw new MoneyAlreadyUsed;
            }
        } elseif ($amount->exceeds(Money::sum($sources->map(fn (PaymentAllocation $a) => $a->amount)))) {
            throw new AllocationExceedsPayment;
        }
    }

    private function assertChangeable(FinancialTransaction $tx): void
    {
        if (! $this->isChangeable($tx->withoutRelations())) {
            throw new AllocationsFixed;
        }
    }

    private function end(ActorContext $actor, PaymentAllocation $allocation, string $reason): void
    {
        $allocation->update([
            'status' => AllocationStatus::Voided,
            'voided_at' => now(),
            'voided_by_user_id' => $actor->user->id,
            'void_reason' => $reason,
        ]);
    }

    /** @return array<string, int> */
    private static function facts(AllocationLine $line): array
    {
        return ['amount' => $line->amount->piasters, $line->column() => $line->target->id];
    }
}
