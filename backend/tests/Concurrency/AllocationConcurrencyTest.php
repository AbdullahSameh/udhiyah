<?php

declare(strict_types=1);

use App\Domain\Finance\AllocationLine;
use App\Domain\Finance\AllocationService;
use App\Domain\Finance\Exceptions\AllocationExceedsPayment;
use App\Domain\Shared\Exceptions\ConcurrentModification;

it('lets only one of two people allocate the last of a payment', function () {
    $s = season();
    [$r, $other] = [reservation($s, customer()), reservation($s, customer('01012345678'))];
    $tx = pay($r->customer, $s, '1000');
    $userId = user()->id;
    $b = secondConnection();
    $b->beginTransaction();
    $b->table('payment_allocations')->insert(['transaction_id' => $tx->id, 'season_id' => $s->id, 'reservation_id' => $other->id, 'amount' => 100_000, 'created_by_user_id' => $userId]);
    withLockTimeout();
    $allocate = fn () => app(AllocationService::class)->allocate(actor(), $tx, new AllocationLine($r, egp('1000')));

    expect($allocate)->toThrow(ConcurrentModification::class);
    $b->commit();
    expect($allocate)->toThrow(AllocationExceedsPayment::class)
        ->and(balances()->reservationNetPaid($other)->piasters)->toBe(100_000);
});
