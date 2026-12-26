<?php

declare(strict_types=1);

use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Shared\Exceptions\ConcurrentModification;

it('saves once when two people confirm at the same moment (A-33)', function () {
    season();
    $d = draft(DraftType::CustomerPayment, ['payer' => ['id' => customer()->id], ...paid(500_000)]);
    $other = user();
    $b = secondConnection();
    $b->beginTransaction();
    $b->table('operation_drafts')->where('id', $d->id)->lockForUpdate()->get();
    withLockTimeout();
    expect(fn () => post($d))->toThrow(ConcurrentModification::class)->and(FinancialTransaction::count())->toBe(0);

    $b->table('operation_drafts')->where('id', $d->id)->update(['state' => 'posted', 'posted_at' => now(), 'confirmed_by_user_id' => $other->id, 'result' => json_encode(['records' => []])]);
    $b->commit();

    expect(post($d))->state->toBe(DraftState::Posted)->confirmed_by_user_id->toBe($other->id)->and(FinancialTransaction::count())->toBe(0);
});
