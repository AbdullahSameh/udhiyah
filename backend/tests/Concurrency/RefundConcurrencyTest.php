<?php

declare(strict_types=1);

use App\Domain\Finance\Exceptions\RefundTooLarge;
use App\Domain\Shared\BusinessDate;
use App\Domain\Shared\Exceptions\ConcurrentModification;

it('lets only one of two refunds take the last money', function () {
    $s = season();
    $r = reservation($s, customer());
    pay($r->customer, $s, '1000', [[$r, '1000']]);
    [$userId, $accountId] = [user()->id, account()->id];
    $b = secondConnection();
    $b->beginTransaction();
    $b->table('reservations')->where('id', $r->id)->lockForUpdate()->get();
    $tx = $b->table('financial_transactions')->insertGetId([
        'season_id' => $s->id, 'type' => 'customer_refund', 'direction' => 'out', 'amount' => 100_000, 'account_id' => $accountId, 'method' => 'cash', 'reason' => 'رد',
        'occurred_on' => BusinessDate::today()->toDateString(), 'customer_id' => $r->customer_id, 'idempotency_key' => 'b', 'posted_by_user_id' => $userId,
    ]);
    $b->table('payment_allocations')->insert(['transaction_id' => $tx, 'season_id' => $s->id, 'reservation_id' => $r->id, 'amount' => 100_000, 'created_by_user_id' => $userId]);
    withLockTimeout();

    expect(fn () => refund($r, '1000'))->toThrow(ConcurrentModification::class);
    $b->commit();
    expect(fn () => refund($r, '1000'))->toThrow(RefundTooLarge::class)
        ->and(balances()->reservationNetPaid($r)->piasters)->toBe(0);
});
