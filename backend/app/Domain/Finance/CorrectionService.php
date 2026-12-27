<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Audit\AuditService;
use App\Domain\Finance\Exceptions\AlreadyReversed;
use App\Domain\Finance\Exceptions\CannotReverseReversal;
use App\Domain\Finance\Exceptions\CorrectionTypeMismatch;
use App\Domain\Finance\Exceptions\NothingToCorrect;
use App\Domain\Reservations\Reservation;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\Exceptions\ConcurrentModification;
use App\Domain\Shared\Exceptions\SeasonMismatch;
use App\Domain\Shared\Reason;
use App\Support\Text;

/** Undoes a mistake without erasing it: the original stays, a reversal takes it back, and a correction replaces it. */
final readonly class CorrectionService
{
    public function __construct(
        private AuditService $audit,
        private TransactionPoster $poster,
        private RefundService $refunds,
        private MoneyGuard $guard,
        private ReceiptService $receipts,
    ) {}

    /** Returns the reversal. It has the date of the original, so the mistake never shows as two movements (A-23). */
    public function reverse(ActorContext $actor, FinancialTransaction $tx, string $reason, string $key): FinancialTransaction
    {
        $actor->assertActive();
        $reason = Reason::required($reason);

        return $this->poster->once($key, self::reversalOf($tx), null, function (string $key) use ($actor, $tx, $reason): FinancialTransaction {
            $lines = $this->lock($tx, FinanceLocks::in($tx->season_id));
            $reversal = $this->postReversal($actor, $tx, $lines, $reason, $key);
            $this->guard->assertReservations(self::reservationIds($lines));
            $this->guard->assertCredit($tx->customer_id, $tx->season_id);

            return $reversal;
        });
    }

    /**
     * Returns the replacement. The type and season stay; everything else may change. Whether the money still covers what
     * was refunded or kept is checked once, on the final numbers.
     */
    public function correct(
        ActorContext $actor,
        FinancialTransaction $tx,
        CustomerPaymentData|FarmPaymentData|OtherOutflowData|TransferData|RefundData $data,
        string $reason,
        string $key,
    ): FinancialTransaction {
        $actor->assertActive();
        $reason = Reason::required($reason);
        $columns = [...$data->columns(), 'correction_of_tx_id' => $tx->id];
        $newLines = $data->lines();

        return $this->poster->once($key, $columns, $newLines, function (string $key) use ($actor, $tx, $data, $columns, $newLines, $reason): FinancialTransaction {
            if ($tx->type !== TransactionType::Reversal && $columns['type'] !== $tx->type) {
                throw new CorrectionTypeMismatch;
            }
            if ($columns['season_id'] !== $tx->season_id) {
                throw new SeasonMismatch;
            }
            $oldLines = $this->lock($tx, FinanceLocks::forPosting($columns, $newLines));
            // Otherwise "saved" would be the answer although the mistake is still there.
            if (TransactionPoster::says($tx, $data->columns()) && self::isSamePlaces($oldLines, $newLines)) {
                throw new NothingToCorrect;
            }
            $reversalKey = Text::required("{$key}:reversal", 'operation_key', TransactionPoster::MAX_KEY);
            $reversal = $this->postReversal($actor, $tx, $oldLines, $reason, $reversalKey);

            if ($data instanceof RefundData) {
                $columns['refund_of_tx_id'] = $this->refunds->origin($data);
            }
            // The money was on these reservations already, so a cancelled one among them isn't getting new money (A-24).
            $replacement = $this->poster->post($actor, $columns, $newLines, $key, cancelledAllowed: self::reservationIds($oldLines));

            $this->receipts->copy($actor, $tx, $replacement);

            $this->guard->assertReservations([...self::reservationIds($oldLines), ...self::reservationIds($newLines)]);
            foreach (array_unique([$tx->customer_id, $replacement->customer_id]) as $customerId) {
                $this->guard->assertCredit($customerId, $tx->season_id);
            }
            $this->audit->record($actor, 'transaction.corrected', 'financial_transaction', $tx->id,
                after: ['reversal_id' => $reversal->id, 'replacement_id' => $replacement->id], reason: $reason);

            return $replacement;
        });
    }

    /**
     * Locks everything the transaction touches and says where its money is now.
     *
     * @return list<AllocationLine>
     */
    private function lock(FinancialTransaction $tx, FinanceLocks $locks): array
    {
        $before = $this->lines($tx);
        $locks->transaction($tx)->posting(['account_id' => $tx->account_id, 'to_account_id' => $tx->to_account_id], $before)->take();
        if ($tx->type === TransactionType::Reversal) {
            throw new CannotReverseReversal;
        }
        if ($tx->reversedBy()->exists()) {
            throw new AlreadyReversed;
        }
        $lines = $this->lines($tx);
        // Money that moved elsewhere before the locks were taken: its new place isn't locked.
        if (self::places($lines) !== self::places($before)) {
            throw new ConcurrentModification;
        }

        return $lines;
    }

    /** @param list<AllocationLine> $lines */
    private function postReversal(ActorContext $actor, FinancialTransaction $tx, array $lines, string $reason, string $key): FinancialTransaction
    {
        $transfer = $tx->to_account_id !== null;

        return $this->poster->post($actor, [
            ...self::reversalOf($tx),
            'season_id' => $tx->season_id,
            'direction' => $tx->direction->opposite(),
            'amount' => $tx->amount,
            'account_id' => $transfer ? $tx->to_account_id : $tx->account_id,
            'to_account_id' => $transfer ? $tx->account_id : null,
            'method' => $tx->method,
            'occurred_on' => $tx->occurred_on,
            'customer_id' => $tx->customer_id,
            'farm_id' => $tx->farm_id,
            'outflow_category' => $tx->outflow_category,
            'reason' => $reason,
        ], $lines, $key);
    }

    /** @return array{type: TransactionType, reverses_tx_id: int} */
    private static function reversalOf(FinancialTransaction $tx): array
    {
        return ['type' => TransactionType::Reversal, 'reverses_tx_id' => $tx->id];
    }

    /** @return list<AllocationLine> */
    private function lines(FinancialTransaction $tx): array
    {
        return array_values($tx->activeAllocations()->with(['reservation', 'farmOrder', 'installment'])->orderBy('id')->get()
            ->map(fn (PaymentAllocation $a) => new AllocationLine($a->target(), $a->amount))->all());
    }

    /**
     * @param  list<AllocationLine>  $lines
     * @return list<array{string, int, int}>
     */
    private static function places(array $lines): array
    {
        return array_map(fn (AllocationLine $l) => [$l->column(), $l->target->id, $l->amount->piasters], $lines);
    }

    /**
     * In any order.
     *
     * @param  list<AllocationLine>  $a
     * @param  list<AllocationLine>  $b
     */
    private static function isSamePlaces(array $a, array $b): bool
    {
        [$a, $b] = [self::places($a), self::places($b)];
        sort($a);
        sort($b);

        return $a === $b;
    }

    /**
     * @param  list<AllocationLine>  $lines
     * @return list<int>
     */
    private static function reservationIds(array $lines): array
    {
        return array_values(array_filter(array_map(fn (AllocationLine $l) => $l->target instanceof Reservation ? $l->target->id : null, $lines)));
    }
}
