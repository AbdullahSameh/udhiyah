<?php

declare(strict_types=1);

use App\Domain\Finance\Exceptions\OperationKeyReused;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Shared\BusinessDate;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/** Lets another request post with key 'k1' right after this one looked for the key and found nothing. */
function postMeanwhile(array $row): void
{
    $done = false;
    DB::listen(function (QueryExecuted $query) use ($row, &$done): void {
        if (! $done && $query->connectionName === 'pgsql' && preg_match('/^select .*idempotency_key/', $query->sql) === 1) {
            $done = true;
            secondConnection()->table('financial_transactions')->insert($row);
        }
    });
}

function customerPaymentRow(int $seasonId, int $customerId, int $piasters): array
{
    return [
        'season_id' => $seasonId, 'type' => 'customer_payment', 'direction' => 'in', 'amount' => $piasters, 'account_id' => account()->id, 'method' => 'cash',
        'occurred_on' => BusinessDate::today()->toDateString(), 'customer_id' => $customerId, 'idempotency_key' => 'k1', 'posted_by_user_id' => user()->id,
    ];
}

it('returns the payment another request just posted with the same key', function () {
    [$s, $c] = [season(), customer()];
    postMeanwhile(customerPaymentRow($s->id, $c->id, 500_000));

    $tx = pay($c, $s, '5000', key: 'k1');

    expect($tx->id)->toBe(FinancialTransaction::sole()->id);
});

it('refuses the key when the other request posted something else', function () {
    [$s, $c] = [season(), customer()];
    postMeanwhile(customerPaymentRow($s->id, $c->id, 600_000));

    expect(fn () => pay($c, $s, '5000', key: 'k1'))->toThrow(OperationKeyReused::class)
        ->and(FinancialTransaction::sole()->amount->piasters)->toBe(600_000);
});
