<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Finance\Exceptions\PossibleDuplicate;
use Illuminate\Database\Eloquent\Collection;

/**
 * Finds money that looks recorded already: the same customer, farm or expense category, amount, method and date (D-40).
 * All of them must match: the same amount on another day is a normal installment. The season isn't compared, because the
 * first one may have been put in the wrong season. A receipt used before is a question of its own (ReceiptService).
 */
final class DuplicateDetector
{
    /** @return Collection<int, FinancialTransaction> */
    public function similarTo(PostingData $data): Collection
    {
        $columns = $data->columns();
        $same = ['type', 'customer_id', 'farm_id', 'outflow_category', 'amount', 'method', 'occurred_on'];

        // The model turns every value into what the column stores.
        $values = new FinancialTransaction(array_intersect_key($columns, array_flip($same)))->getAttributes();

        return FinancialTransaction::query()
            ->where($values)
            ->whereDoesntHave('reversedBy')
            ->orderBy('id')
            ->get();
    }

    public function assertNone(PostingData $data): void
    {
        $similar = $this->similarTo($data);
        if ($similar->isNotEmpty()) {
            throw new PossibleDuplicate(array_values($similar->map(fn (FinancialTransaction $tx) => $tx->reference)->all()));
        }
    }
}
