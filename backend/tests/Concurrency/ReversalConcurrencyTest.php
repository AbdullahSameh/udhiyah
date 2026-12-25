<?php

declare(strict_types=1);

use App\Domain\Finance\CorrectionService;
use App\Domain\Finance\Exceptions\AlreadyReversed;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Shared\Exceptions\ConcurrentModification;

it('reverses once when two people try', function () {
    $s = season();
    $tx = pay(customer(), $s, '1000');
    $row = array_intersect_key($tx->getAttributes(), array_flip(['season_id', 'amount', 'account_id', 'method', 'occurred_on', 'customer_id', 'posted_by_user_id']));
    $b = secondConnection();
    $b->beginTransaction();
    $b->table('financial_transactions')->insert($row + ['type' => 'reversal', 'direction' => 'out', 'reason' => 'خطأ', 'reverses_tx_id' => $tx->id, 'idempotency_key' => 'b']);
    withLockTimeout();
    $reverse = fn () => app(CorrectionService::class)->reverse(actor(), $tx, 'خطأ', 'a');

    expect($reverse)->toThrow(ConcurrentModification::class);
    $b->commit();
    expect($reverse)->toThrow(AlreadyReversed::class)
        ->and(FinancialTransaction::where('type', 'reversal')->count())->toBe(1);
});
