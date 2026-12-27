<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Audit\AuditService;
use App\Domain\Finance\Exceptions\AccountInactive;
use App\Domain\Finance\Exceptions\InvalidTransactionDate;
use App\Domain\Finance\Exceptions\OperationKeyReused;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\BusinessDate;
use App\Domain\Shared\Transactions;
use App\Support\Money;
use App\Support\Text;
use BackedEnum;
use Closure;
use DateTimeInterface;

/** The only class that inserts a transaction. */
final readonly class TransactionPoster
{
    public const int MAX_KEY = 100;

    public function __construct(private AuditService $audit, private AllocationWriter $allocations) {}

    /**
     * Runs $post in one database transaction, once per operation key. A repeated key with the same data returns
     * what was already posted, so a double click or a retry after a slow answer saves nothing twice.
     *
     * @param  array<string, mixed>  $columns
     * @param  list<AllocationLine>|null  $lines  null when they follow from the columns
     * @param  Closure(string): FinancialTransaction  $post  gets the cleaned key
     */
    public function once(string $key, array $columns, ?array $lines, Closure $post): FinancialTransaction
    {
        $key = Text::required($key, 'operation_key', self::MAX_KEY);
        $posted = $this->posted($key, $columns, $lines);
        if ($posted !== null) {
            return $posted;
        }

        try {
            return Transactions::run(fn () => $post($key));
        } catch (OperationKeyReused $e) {
            // Another request posted with this key after the first look.
            return $this->posted($key, $columns, $lines) ?? throw $e;
        }
    }

    /**
     * The caller holds the locks (FinanceLocks) and has checked everything that isn't about the row itself.
     *
     * @param  array<string, mixed>  $columns
     * @param  list<AllocationLine>  $lines
     * @param  list<int>  $cancelledAllowed  reservations that may get money although they are cancelled
     */
    public function post(ActorContext $actor, array $columns, array $lines, string $key, array $cancelledAllowed = []): FinancialTransaction
    {
        $tx = new FinancialTransaction([
            ...$columns,
            'idempotency_key' => $key,
            'source_draft_id' => $actor->draftId,
            'posted_by_user_id' => $actor->user->id,
        ]);
        if ($tx->type !== TransactionType::Reversal) {
            $this->assertAccounts($tx);
        }
        $tx->save();
        $this->allocations->write($actor, $tx, $lines, $cancelledAllowed);

        // Ids and amounts only: names, phones and free text stay in their own tables.
        $facts = array_diff_key($columns, array_flip(['reason', 'payee_text', 'paid_by_note', 'external_ref']));
        $this->audit->record($actor, $this->auditAction($tx->type), 'financial_transaction', $tx->id, after: [
            ...array_filter(array_map(self::plain(...), $facts), fn ($value) => $value !== null),
            'allocations' => array_map(fn (AllocationLine $line) => [$line->column() => $line->target->id, 'amount' => $line->amount->piasters], $lines),
        ], reason: $columns['reason'] ?? null);

        return $tx->refresh();
    }

    /**
     * Whether the transaction has exactly these values.
     *
     * @param  array<string, mixed>  $columns
     */
    public static function says(FinancialTransaction $tx, array $columns): bool
    {
        return array_all($columns, fn (mixed $value, string $column) => self::plain($tx->getAttribute($column)) === self::plain($value));
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  list<AllocationLine>|null  $lines
     */
    private function posted(string $key, array $columns, ?array $lines): ?FinancialTransaction
    {
        $tx = FinancialTransaction::query()->firstWhere('idempotency_key', $key);
        if ($tx === null) {
            return null;
        }
        if (! self::says($tx, $columns)) {
            throw new OperationKeyReused;
        }
        if ($lines !== null && $this->firstLines($tx) !== self::sorted(array_map(fn (AllocationLine $l) => [$l->column(), $l->target->id, $l->amount->piasters], $lines))) {
            throw new OperationKeyReused;
        }

        return $tx;
    }

    /**
     * The allocations saved together with the transaction, whatever happened to them since.
     *
     * @return list<array{string, int, int}>
     */
    private function firstLines(FinancialTransaction $tx): array
    {
        $rows = $tx->allocations()->whereIn('created_at', FinancialTransaction::query()->select('posted_at')->whereKey($tx->id))->get();

        return self::sorted(array_values($rows->map(fn (PaymentAllocation $a) => match (true) {
            $a->reservation_id !== null => ['reservation_id', $a->reservation_id, $a->amount->piasters],
            $a->farm_order_id !== null => ['farm_order_id', $a->farm_order_id, $a->amount->piasters],
            default => ['farm_installment_id', (int) $a->farm_installment_id, $a->amount->piasters],
        })->all()));
    }

    private function assertAccounts(FinancialTransaction $tx): void
    {
        $accounts = FinancialAccount::query()->whereIn('id', array_filter([$tx->account_id, $tx->to_account_id]))->get();
        foreach ($accounts as $account) {
            if (! $account->is_active) {
                throw new AccountInactive;
            }
            if ($tx->occurred_on->lessThan($account->opening_balance_on) || $tx->occurred_on->greaterThan(BusinessDate::today())) {
                throw new InvalidTransactionDate($account->opening_balance_on);
            }
        }
    }

    private function auditAction(TransactionType $type): string
    {
        return match ($type) {
            TransactionType::CustomerPayment => 'payment.posted',
            TransactionType::CustomerRefund => 'refund.posted',
            TransactionType::FarmPayment => 'farm_payment.posted',
            TransactionType::OtherOutflow => 'other_outflow.posted',
            TransactionType::Transfer => 'transfer.posted',
            TransactionType::Reversal => 'transaction.reversed',
        };
    }

    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Money => $value->piasters,
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            default => $value,
        };
    }

    /**
     * @param  list<array{string, int, int}>  $lines
     * @return list<array{string, int, int}>
     */
    private static function sorted(array $lines): array
    {
        sort($lines);

        return $lines;
    }
}
