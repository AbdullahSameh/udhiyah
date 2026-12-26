<?php

declare(strict_types=1);

use App\Domain\Customers\Exceptions\PhoneAlreadyRegistered;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\Exceptions\StaleDraft;
use App\Domain\Finance\AllocationService;
use App\Domain\Finance\Exceptions\KeptAmountTooLarge;
use App\Domain\Finance\Exceptions\RefundTooLarge;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\OutflowCategory;

it('keeps 1,250 and refunds 8,750, and refuses more (AC-51)', function () {
    $s = season();
    $r = reservation($s, customer());
    pay($r->customer, $s, '10,000', [[$r, '10,000']]);
    cancelReservation($r);
    $kept = draft(DraftType::KeptAmount, ['reservation' => $r->id, 'amount' => 1_000_100, 'reason' => 'x']);
    expect(fn () => post($kept))->toThrow(KeptAmountTooLarge::class)->and($kept->fresh()->state)->toBe(DraftState::NeedsReview);
    post(draft(DraftType::KeptAmount, ['reservation' => $r->id, 'amount' => 125_000, 'reason' => 'مصاريف']));

    $refund = fn (int $amount) => draft(DraftType::Refund, ['reservation' => $r->id, ...paid($amount), 'reason' => 'اعتذر']);
    $tooMuch = $refund(875_100);
    expect(fn () => post($tooMuch))->toThrow(RefundTooLarge::class)->and($tooMuch->fresh()->state)->toBe(DraftState::NeedsReview);
    post($refund(875_000));
    expect(balances()->available($r)->isZero())->toBeTrue();
});

it('refunds the credit of a customer', function () {
    $s = season();
    $c = customer();
    pay($c, $s, '1,000');
    $d = draft(DraftType::Refund, ['customer' => ['id' => $c->id]]);
    expect(array_map(fn ($f) => $f->name, app(DraftService::class)->missing($d)))->toContain('reservation');
    $d = app(DraftService::class)->answer(actor(), $d, ['reservation' => 0, ...paid(40_000), 'reason' => 'طلب'], $d->version);
    post($d);

    expect(balances()->customerCredit($c->id, $s->id)->piasters)->toBe(60_000);
});

it('corrects a farm payment down to what the farm kept (AC-58)', function () {
    $s = season();
    $o = farmOrder($s);
    $tx = payFarm($o->farm, $s, '38,650', [[$o, '38,650']]);
    post(draft(DraftType::Correction, ['transaction' => $tx->id, 'amount' => 3_775_000, 'reason' => 'المزرعة ردت 900']));

    expect(balances()->farmOrderPaid($o)->piasters)->toBe(3_775_000)->and($tx->fresh()->correctedBy->amount->piasters)->toBe(3_775_000);
});

it('starts a correction with everything as it is now', function (Closure $post, array $fields) {
    $s = season();
    $tx = $post($s);
    $d = draft(DraftType::Correction, ['transaction' => $tx->id]);
    expect(array_map(fn ($f) => $f->name, app(DraftService::class)->missing($d)))->toBe(['reason'])->and($d->given()->all())->toHaveKeys($fields);

    post(app(DraftService::class)->answer(actor(), $d, ['date' => '2026-02-01', 'reason' => 'التاريخ'], $d->version));
    $new = $tx->fresh()->correctedBy;
    $facts = ['season_id', 'type', 'direction', 'account_id', 'to_account_id', 'method', 'customer_id', 'farm_id', 'outflow_category', 'payee_text', 'reason', 'paid_by_note', 'external_ref'];
    expect($new->occurred_on->toDateString())->toBe('2026-02-01')->and($new->only($facts))->toEqual($tx->only($facts))
        ->and($new->activeAllocations->map->only(['reservation_id', 'farm_order_id', 'amount'])->toArray())->toEqual($new->type->value === 'customer_payment' ? $tx->allocations->map->only(['reservation_id', 'farm_order_id', 'amount'])->toArray() : $new->activeAllocations->map->only(['reservation_id', 'farm_order_id', 'amount'])->toArray());
})->with([
    'customer payment' => [function ($s) {
        $r = reservation($s, customer());

        return pay($r->customer, $s, '1,000', [[$r, '400']]);
    }, ['payer', 'amount', 'method', 'account', 'lines', 'date']],
    'expense' => [fn ($s) => spend($s, OutflowCategory::Other, '100'), ['category', 'amount', 'purpose']],
    'transfer' => [fn ($s) => transfer($s, '100', account(), account('البنك')), ['account', 'to_account', 'amount']],
    'refund' => [function ($s) {
        $r = reservation($s, customer());
        pay($r->customer, $s, '1,000', [[$r, '1,000']]);

        return refund($r, '100');
    }, ['amount', 'method', 'account', 'purpose']],
]);

it('shows a correction again when the money was put elsewhere meanwhile', function () {
    $s = season();
    [$a, $b] = [reservation($s, customer()), reservation($s, customer('01012345678'))];
    $tx = pay($a->customer, $s, '1,000', [[$a, '1,000']]);
    $d = draft(DraftType::Correction, ['transaction' => $tx->id, 'amount' => 90_000, 'reason' => 'x']);
    app(AllocationService::class)->moveMoney(actor(), $a, $b, egp('1,000'), 'نقل');

    expect(fn () => post($d))->toThrow(StaleDraft::class);
    post(app(DraftService::class)->refresh(actor(), $d->fresh()));
    expect(balances()->reservationNetPaid($a)->isZero())->toBeTrue()->and(balances()->reservationNetPaid($b)->piasters)->toBe(90_000);
});

it('moves the overpaid 900 to another order of the same farm (AC-53)', function () {
    $s = season();
    [$a, $b] = [farmOrder($s, 1), farmOrder($s, 1)];
    payFarm($a->farm, $s, '900', [[$a, '900']]);
    post(draft(DraftType::MoveMoney, ['from' => ['order' => $a->id], 'to' => ['order' => $b->id], 'amount' => 90_000, 'reason' => 'زيادة']));

    expect(balances()->farmOrderPaid($a)->isZero())->toBeTrue()->and(balances()->farmOrderPaid($b)->piasters)->toBe(90_000);
});

it('splits one payment over three reservations of three customers (AC-18)', function () {
    $s = season();
    $rs = [reservation($s, customer()), reservation($s, customer('01012345678')), reservation($s, customer('01212345678'))];
    post(draft(DraftType::CustomerPayment, ['payer' => ['id' => $rs[0]->customer_id], ...paid(3_000_000), 'lines' => [
        ['reservation' => $rs[0]->id, 'amount' => 1_500_000], ['reservation' => $rs[1]->id, 'amount' => 500_000], ['reservation' => $rs[2]->id, 'amount' => null],
    ]]));

    expect(FinancialTransaction::count())->toBe(1)->and(array_map(fn ($r) => balances()->reservationNetPaid($r)->piasters, $rs))->toBe([1_500_000, 500_000, 1_000_000]);
});

it('refuses a number that belongs to someone else (AC-13)', function () {
    customer();
    $other = customer('01012345678');
    expect(fn () => draft(DraftType::CustomerAddPhone, ['customer' => ['id' => $other->id], 'phone' => '+201112345678']))->toThrow(PhoneAlreadyRegistered::class)
        ->and(fn () => draft(DraftType::CustomerCreate, ['name' => 'x', 'phone' => '01112345678']))->toThrow(PhoneAlreadyRegistered::class);
});
