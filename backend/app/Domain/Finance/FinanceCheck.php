<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Looks for money that doesn't add up. The services and the database already prevent each of these, so a finding means that
 * something went around them. It names records only by number: the result is written to the log.
 */
final readonly class FinanceCheck
{
    public function __construct(private BalanceService $balances) {}

    /** @return list<string> */
    public function problems(): array
    {
        return [
            ...$this->keptMoreThanPaid(),
            ...$this->negativeBalances(),
            ...$this->overAllocated(),
            ...$this->wrongReversals(),
        ];
    }

    /** @return list<string> */
    private function keptMoreThanPaid(): array
    {
        $problems = [];
        Reservation::query()->select(['id', 'kept_amount'])->chunkById(500, function ($reservations) use (&$problems): void {
            $paid = $this->balances->netPaidByReservation(array_values($reservations->modelKeys()));
            foreach ($reservations as $reservation) {
                if ($reservation->kept_amount->exceeds($paid[$reservation->id])) {
                    $problems[] = "kept more than paid: {$reservation->reference}";
                }
            }
        });

        return $problems;
    }

    /** @return list<string> */
    private function negativeBalances(): array
    {
        $problems = [];
        foreach (Season::query()->orderBy('id')->pluck('id') as $seasonId) {
            $negative = fn (array $amounts): array => array_keys(array_filter($amounts, fn (Money $amount) => $amount->isNegative()));
            foreach ($negative($this->balances->customerCredits($seasonId)) as $id) {
                $problems[] = "negative credit: customer {$id} in season {$seasonId}";
            }
            foreach ($negative($this->balances->farmsUnallocated($seasonId)) as $id) {
                $problems[] = "negative unallocated farm money: farm {$id} in season {$seasonId}";
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private function overAllocated(): array
    {
        return $this->transactions('allocations exceed the amount', <<<'SQL'
            SELECT t.id FROM financial_transactions t
            JOIN payment_allocations a ON a.transaction_id = t.id AND a.status = 'active'
            GROUP BY t.id, t.amount HAVING sum(a.amount) > t.amount ORDER BY t.id
            SQL);
    }

    /**
     * A reversal has the season, amount, party and allocations of its original, and moves the money back.
     *
     * @return list<string>
     */
    private function wrongReversals(): array
    {
        return $this->transactions('reversal differs from its original', <<<'SQL'
            WITH active AS (
                SELECT transaction_id, string_agg(concat_ws(':', coalesce(reservation_id, 0), coalesce(farm_order_id, 0), coalesce(farm_installment_id, 0), amount), ','
                    ORDER BY reservation_id, farm_order_id, farm_installment_id, amount) AS places
                FROM payment_allocations WHERE status = 'active' GROUP BY transaction_id
            )
            SELECT r.id FROM financial_transactions r
            JOIN financial_transactions o ON o.id = r.reverses_tx_id
            LEFT JOIN active ra ON ra.transaction_id = r.id
            LEFT JOIN active oa ON oa.transaction_id = o.id
            WHERE (r.season_id, r.amount, r.customer_id, r.farm_id, r.outflow_category, ra.places)
                    IS DISTINCT FROM (o.season_id, o.amount, o.customer_id, o.farm_id, o.outflow_category, oa.places)
                OR r.direction <> CASE o.direction WHEN 'in' THEN 'out' WHEN 'out' THEN 'in' ELSE o.direction END
                OR r.account_id <> coalesce(o.to_account_id, o.account_id)
                OR r.to_account_id IS DISTINCT FROM CASE WHEN o.to_account_id IS NOT NULL THEN o.account_id END
            ORDER BY r.id
            SQL);
    }

    /** @return list<string> */
    private function transactions(string $rule, string $sql): array
    {
        $ids = array_map(fn (object $row): int => (int) $row->id, DB::select($sql));

        return array_values(FinancialTransaction::query()->whereKey($ids)->orderBy('id')->get(['id'])
            ->map(fn (FinancialTransaction $tx) => "{$rule}: {$tx->reference}")->all());
    }
}
