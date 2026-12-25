<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Seasons\Season;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Inserts a customer payment of 10,000 EGP straight into the table, changed by $overrides. */
function rawTx(array $overrides = []): int
{
    return DB::table('financial_transactions')->insertGetId($overrides + [
        'season_id' => (Season::first() ?? season())->id,
        'type' => 'customer_payment',
        'direction' => 'in',
        'amount' => 1_000_000,
        'account_id' => account()->id,
        'method' => 'cash',
        'occurred_on' => '2026-12-20',
        'customer_id' => (Customer::first() ?? customer())->id,
        'idempotency_key' => (string) Str::uuid(),
        'posted_by_user_id' => user()->id,
    ]);
}

function rawFarmTx(int $farmId, array $overrides = []): int
{
    return rawTx($overrides + ['type' => 'farm_payment', 'direction' => 'out', 'customer_id' => null, 'farm_id' => $farmId]);
}

function rawAllocation(int $tx, array $target, int $piasters): int
{
    return DB::table('payment_allocations')->insertGetId($target + [
        'transaction_id' => $tx,
        'season_id' => DB::table('financial_transactions')->where('id', $tx)->value('season_id'),
        'amount' => $piasters,
        'created_by_user_id' => user()->id,
    ]);
}

/** The reversal the database expects for $tx, with every active allocation copied, changed by $overrides. */
function rawReversal(int $tx, array $overrides = [], bool $withAllocations = true): int
{
    return DB::transaction(function () use ($tx, $overrides, $withAllocations): int {
        $original = (array) DB::table('financial_transactions')->find($tx);
        $copied = array_intersect_key($original, array_flip(['season_id', 'amount', 'method', 'customer_id', 'farm_id', 'outflow_category', 'occurred_on', 'account_id', 'to_account_id']));
        $id = rawTx($overrides + [
            'type' => 'reversal',
            'direction' => ['in' => 'out', 'out' => 'in', 'internal' => 'internal'][$original['direction']],
            'reverses_tx_id' => $tx,
            'reason' => 'خطأ',
        ] + $copied);
        if ($withAllocations) {
            foreach (DB::table('payment_allocations')->where(['transaction_id' => $tx, 'status' => 'active'])->get() as $a) {
                rawAllocation($id, ['reservation_id' => $a->reservation_id, 'farm_order_id' => $a->farm_order_id, 'farm_installment_id' => $a->farm_installment_id], $a->amount);
            }
        }

        return $id;
    });
}

function rawVoid(int $allocation, array $overrides = []): int
{
    return DB::table('payment_allocations')->where('id', $allocation)
        ->update($overrides + ['status' => 'voided', 'voided_at' => now(), 'void_reason' => 'نقل', 'voided_by_user_id' => user()->id]);
}

it('rejects an impossible transaction', function (array $values) {
    expect(fn () => rawTx($values))->toThrow(QueryException::class, '23514');
})->with([
    'zero' => [['amount' => 0]],
    'negative' => [['amount' => -100]],
    'another currency' => [['currency' => 'USD']],
    'an unknown type' => [['type' => 'gift']],
    'an unknown method' => [['method' => 'cheque']],
    'a payment going out' => [['direction' => 'out']],
    'a payment without a customer' => [['customer_id' => null]],
    'an outflow without a category (D-20)' => [['type' => 'other_outflow', 'direction' => 'out', 'customer_id' => null, 'reason' => 'x']],
    'a payment with a category' => [['outflow_category' => 'other']],
    'an expense without a reason' => [['type' => 'other_outflow', 'direction' => 'out', 'customer_id' => null, 'outflow_category' => 'other']],
    'a refund without a reason' => [['type' => 'customer_refund', 'direction' => 'out']],
    'a transfer without a second account' => [['type' => 'transfer', 'direction' => 'internal', 'customer_id' => null]],
    'no method' => [['method' => null]],
    'a reversal of nothing' => [['type' => 'reversal', 'direction' => 'out', 'reason' => 'x']],
]);

it('rejects a transfer from an account to itself', function () {
    expect(fn () => rawTx(['type' => 'transfer', 'direction' => 'internal', 'customer_id' => null, 'to_account_id' => account()->id]))
        ->toThrow(QueryException::class, '23514');
});

it('uses an operation key once', function () {
    rawTx(['idempotency_key' => 'k']);

    expect(fn () => rawTx(['idempotency_key' => 'k']))->toThrow(QueryException::class, 'financial_transactions_idempotency_key_unique');
});

it('never changes or deletes a transaction', function () {
    $id = rawTx();

    expect(fn () => DB::table('financial_transactions')->where('id', $id)->update(['amount' => 1]))->toThrow(QueryException::class, 'UD020')
        ->and(fn () => DB::table('financial_transactions')->where('id', $id)->delete())->toThrow(QueryException::class, 'UD020');
});

it('caps allocations at the amount of the transaction (AC-36)', function () {
    $s = season();
    $tx = rawTx(['season_id' => $s->id]);
    $r = reservation($s, customer('01012345678'));
    rawAllocation($tx, ['reservation_id' => $r->id], 600_000);

    expect(fn () => rawAllocation($tx, ['reservation_id' => $r->id], 400_001))->toThrow(QueryException::class, 'UD030')
        ->and(rawAllocation($tx, ['reservation_id' => $r->id], 400_000))->toBeInt();
});

it('rejects a farm payment on another farm\'s order', function () {
    $s = season();
    $o = farmOrder($s);
    $installment = DB::table('farm_installments')->insertGetId(['farm_order_id' => $o->id, 'season_id' => $s->id, 'seq' => 1]);
    $other = rawFarmTx(farm('مزرعة البركة')->id);

    expect(fn () => rawAllocation($other, ['farm_order_id' => $o->id], 100))->toThrow(QueryException::class, 'UD031')
        ->and(fn () => rawAllocation($other, ['farm_installment_id' => $installment], 100))->toThrow(QueryException::class, 'UD031')
        ->and(rawAllocation(rawFarmTx($o->farm_id), ['farm_installment_id' => $installment], 100))->toBeInt();
});

it('rejects an allocation on the wrong kind of target', function () {
    $s = season();
    $o = farmOrder($s);
    $r = reservation($s, customer());
    $transfer = rawTx(['type' => 'transfer', 'direction' => 'internal', 'customer_id' => null, 'to_account_id' => account('بنك')->id]);

    expect(fn () => rawAllocation(rawTx(), ['farm_order_id' => $o->id], 100))->toThrow(QueryException::class, 'UD031')
        ->and(fn () => rawAllocation(rawFarmTx($o->farm_id), ['reservation_id' => $r->id], 100))->toThrow(QueryException::class, 'UD031')
        ->and(fn () => rawAllocation($transfer, ['reservation_id' => $r->id], 100))->toThrow(QueryException::class, 'UD031')
        ->and(fn () => rawAllocation(rawTx(), [], 100))->toThrow(QueryException::class, '23514')
        ->and(fn () => rawAllocation(rawTx(), ['reservation_id' => $r->id, 'farm_order_id' => $o->id], 100))->toThrow(QueryException::class, '23514');
});

it('rejects an allocation to a reservation of another season', function () {
    $tx = rawTx(['season_id' => season(2027)->id]);
    $r = reservation(season(2028), Customer::sole());

    expect(fn () => rawAllocation($tx, ['reservation_id' => $r->id], 100))->toThrow(QueryException::class, '23503');
});

it('only lets an allocation be voided once, with a reason', function () {
    $s = season();
    $r = reservation($s, customer());
    $a = rawAllocation(rawTx(), ['reservation_id' => $r->id], 500);
    $row = fn () => DB::table('payment_allocations')->where('id', $a);

    expect(fn () => $row()->update(['amount' => 400]))->toThrow(QueryException::class, 'UD021')
        ->and(fn () => rawVoid($a, ['void_reason' => null]))->toThrow(QueryException::class, 'UD021')
        ->and(fn () => rawVoid($a, ['amount' => 400]))->toThrow(QueryException::class, 'UD021')
        ->and(rawVoid($a))->toBe(1)
        ->and(fn () => rawVoid($a))->toThrow(QueryException::class, 'UD021')
        ->and(fn () => $row()->update(['status' => 'active', 'voided_at' => null, 'void_reason' => null]))->toThrow(QueryException::class, 'UD021')
        ->and(fn () => $row()->delete())->toThrow(QueryException::class, 'UD021');
});

it('rejects a reversal that differs from its original', function (array $overrides) {
    $tx = rawTx();
    $overrides = array_map(fn ($v) => $v instanceof Closure ? $v() : $v, $overrides);

    expect(fn () => rawReversal($tx, $overrides))->toThrow(QueryException::class, 'UD032');
})->with([
    'amount' => [['amount' => 999_999]],
    'the same direction' => [['direction' => 'in']],
    'another customer' => [['customer_id' => fn () => customer('01512345678')->id]],
    'another date' => [['occurred_on' => '2026-12-21']],
    'another method' => [['method' => 'instapay']],
    'another account' => [['account_id' => fn () => account('بنك')->id]],
]);

it('reverses once, and never a reversal', function () {
    $tx = rawTx();
    $reversal = rawReversal($tx);

    expect(fn () => rawReversal($tx))->toThrow(QueryException::class, 'financial_transactions_reverses_tx_id_unique')
        ->and(fn () => rawReversal($reversal))->toThrow(QueryException::class, 'UD032');
});

it('swaps the accounts of a reversed transfer', function () {
    $transfer = rawTx(['type' => 'transfer', 'direction' => 'internal', 'customer_id' => null, 'method' => null, 'to_account_id' => account('بنك')->id]);

    expect(fn () => rawReversal($transfer))->toThrow(QueryException::class, 'UD032')
        ->and(rawReversal($transfer, ['account_id' => account('بنك')->id, 'to_account_id' => account()->id]))->toBeInt();
});

it('rejects a reversal without the allocations of its original', function () {
    $s = season();
    $r = reservation($s, customer());
    $tx = rawTx();
    rawAllocation($tx, ['reservation_id' => $r->id], 500);

    expect(fn () => rawReversal($tx, withAllocations: false))->toThrow(PDOException::class, 'UD032')
        ->and(rawReversal($tx))->toBeInt();
});

it('freezes the allocations of a reversed transaction', function () {
    $s = season();
    $target = ['reservation_id' => reservation($s, customer())->id];
    $tx = rawTx();
    $a = rawAllocation($tx, $target, 500);
    $reversal = rawReversal($tx);
    $copy = DB::table('payment_allocations')->where('transaction_id', $reversal)->value('id');

    expect(fn () => rawVoid($a))->toThrow(QueryException::class, 'UD033')
        ->and(fn () => rawAllocation($tx, $target, 500))->toThrow(QueryException::class, 'UD033')
        ->and(fn () => rawVoid($copy))->toThrow(QueryException::class, 'UD033')
        ->and(fn () => rawAllocation($reversal, $target, 500))->toThrow(QueryException::class, 'UD033');
});
