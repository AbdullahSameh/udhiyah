<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Finance\AllocationLine;
use App\Domain\Finance\AllocationService;
use App\Domain\Finance\Exceptions\InvalidAllocationTarget;
use App\Domain\Finance\Exceptions\KeptAmountTooLarge;
use App\Domain\Finance\Exceptions\MoneyAlreadyUsed;
use App\Domain\Finance\Exceptions\OperationKeyReused;
use App\Domain\Finance\Exceptions\PossibleDuplicate;
use App\Domain\Finance\Exceptions\RefundTooLarge;
use App\Domain\Finance\Exceptions\ReservationNotCancelled;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\RefundData;
use App\Domain\Finance\RefundService;
use App\Domain\Finance\TransactionType;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Reservations\ReservationService;
use App\Domain\Shared\Exceptions\ReasonRequired;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Support\Exceptions\InvalidValue;
use App\Support\Money;

it('keeps 1,250 of 10,000 and refunds the rest (AC-51)', function () {
    $s = season();
    $r = reservation($s, customer());
    pay($r->customer, $s, '10,000', [[$r, '10,000']]);
    $r = app(ReservationService::class)->cancel(actor(), $r, 'اعتذر');
    $svc = app(RefundService::class);

    expect(fn () => $svc->setKeptAmount(actor(), $r, egp('10,000.01'), 'مصاريف', $r->version))
        ->toThrow(fn (KeptAmountTooLarge $e) => expect($e->context()['max'])->toBe('10,000'));
    $r = $svc->setKeptAmount(actor(), $r, egp('1250'), 'مصاريف', $r->version);

    expect($svc->refundable($r)->piasters)->toBe(875_000)
        ->and(fn () => refund($r, '8,750.01'))->toThrow(fn (RefundTooLarge $e) => expect($e->context()['max'])->toBe('8,750'));

    refund($r, '8750');
    expect(balances()->reservation($r->fresh())->balance()->piasters)->toBe(0)
        ->and(balances()->account(account())->piasters)->toBe(125_000)
        ->and(AuditLog::whereIn('action', ['reservation.kept_amount_set', 'refund.posted'])->count())->toBe(2);
});

it('refunds without cancelling and cancels without refunding (AC-10)', function () {
    $s = season();
    $r = reservation($s, customer());
    pay($r->customer, $s, '10,000', [[$r, '10,000']]);
    refund($r, '4000');
    expect($r->fresh()->isActive())->toBeTrue()->and(balances()->reservationNetPaid($r)->piasters)->toBe(600_000);

    app(ReservationService::class)->cancel(actor(), $r, 'اعتذر');
    expect(balances()->reservationNetPaid($r)->piasters)->toBe(600_000)->and(FinancialTransaction::count())->toBe(2);
});

it('refunds after the cow is bought and weighed, keeping the payment (AC-09)', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $r = reservation($s, customer());
    $o = farmOrder($s, 1, '197');
    seat($s, [$r], cow($o, '450'));
    $payment = pay($r->customer, $s, '10,000', [[$r, '10,000']]);
    payFarm($o->farm, $s, '88,650', [[$o, '88,650']]);

    $refund = refund($r, '10,000');

    expect($payment->fresh())->amount->piasters->toBe(1_000_000)->isReversed()->toBeFalse()
        ->and($refund)->type->toBe(TransactionType::CustomerRefund)->refund_of_tx_id->toBe($payment->id)
        ->and(balances()->reservation($r->fresh())->remaining()->piasters)->toBe(2_375_000);
});

it('leaves the credit in place when a paid, priced reservation in a closed group is cancelled (AC-50)', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $r = reservation($s, customer());
    $g = seat($s, [$r]);
    pay($r->customer, $s, '10,000', [[$r, '10,000']]);
    app(GroupAllocationService::class)->closeGroup(actor(), $g, 'اكتملت');
    app(ReservationService::class)->cancel(actor(), $r, 'اعتذر');

    expect(balances()->reservation($r->fresh()))->remaining()->piasters->toBe(0)->overpaid()->piasters->toBe(1_000_000)
        ->and(FinancialTransaction::count())->toBe(1);
});

it('refunds unallocated credit up to what is left', function () {
    $s = season();
    $r = reservation($s, customer());
    $payment = pay($r->customer, $s, '10,000', [[$r, '4000']]);
    $refund = fn (string $egp, string $key) => app(RefundService::class)->refund(actor(), RefundData::forCredit($s, $r->customer, move($egp), 'طلب المبلغ'), $key);

    expect(fn () => $refund('6000.01', 'k1'))->toThrow(fn (RefundTooLarge $e) => expect($e->context()['max'])->toBe('6,000'))
        ->and($refund('6000', 'k2')->refund_of_tx_id)->toBe($payment->id)
        ->and($refund('6000', 'k2')->id)->toBe(FinancialTransaction::where('type', 'customer_refund')->sole()->id)
        ->and(fn () => $refund('5000', 'k2'))->toThrow(OperationKeyReused::class)
        ->and(balances()->customerCredit($r->customer_id, $s->id)->piasters)->toBe(0);
});

it('does not let refunded credit be allocated again (Review Focus 2)', function () {
    $s = season();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '10,000');
    app(RefundService::class)->refund(actor(), RefundData::forCredit($s, $r->customer, move('4000'), 'طلب جزء'), 'k');
    $allocate = fn (string $egp) => app(AllocationService::class)->allocate(actor(), $tx, new AllocationLine($r, egp($egp)));

    expect(fn () => $allocate('10,000'))->toThrow(MoneyAlreadyUsed::class)->and($allocate('6000')->amount->piasters)->toBe(600_000);
});

it('records the refund for the reservation\'s customer when someone else paid (A-22)', function () {
    $s = season();
    [$payer, $r] = [customer(), reservation($s, customer('01012345678'))];
    pay($payer, $s, '1000', [[$r, '1000']]);
    $refund = refund($r, '1000');

    expect($refund->customer_id)->toBe($r->customer_id)
        ->and(balances()->customerCredit($payer->id, $s->id)->piasters)->toBe(0)
        ->and(balances()->customerCredit($r->customer_id, $s->id)->piasters)->toBe(0)
        ->and(balances()->reservationNetPaid($r)->piasters)->toBe(0);
});

it('links the refund only to a payment it can come from', function () {
    $s = season();
    $r = reservation($s, customer());
    [$a, $b] = [pay($r->customer, $s, '1000', [[$r, '1000']]), pay($r->customer, $s, '2000', [[$r, '2000']])];
    $elsewhere = pay($r->customer, $s, '500');
    $refund = fn (?FinancialTransaction $of, string $key) => app(RefundService::class)->refund(actor(), RefundData::forReservation($r, move('100'), 'جزء', $of), $key, true);

    expect($refund(null, 'k1')->refund_of_tx_id)->toBeNull()      // two payments could be meant
        ->and($refund($b, 'k2')->refund_of_tx_id)->toBe($b->id)
        ->and(fn () => $refund($elsewhere, 'k3'))->toThrow(InvalidAllocationTarget::class);
});

it('needs a reason for the kept amount, also to lower it, and only on a cancelled reservation', function () {
    $s = season();
    $r = reservation($s, customer());
    pay($r->customer, $s, '1000', [[$r, '1000']]);
    $svc = app(RefundService::class);
    expect(fn () => $svc->setKeptAmount(actor(), $r, egp('100'), 'مصاريف', $r->version))->toThrow(ReservationNotCancelled::class);

    $r = app(ReservationService::class)->cancel(actor(), $r, 'اعتذر');
    expect(fn () => $svc->setKeptAmount(actor(), $r, egp('100'), '', $r->version))->toThrow(ReasonRequired::class)
        ->and(fn () => $svc->setKeptAmount(actor(), $r, egp('100'), 'مصاريف', $r->version - 1))->toThrow(StaleVersion::class)
        ->and(fn () => $svc->setKeptAmount(actor(), $r, Money::fromPiasters(-1), 'مصاريف', $r->version))->toThrow(InvalidValue::class);

    $r = $svc->setKeptAmount(actor(), $r, egp('100'), 'مصاريف', $r->version);
    expect(fn () => $svc->setKeptAmount(actor(), $r, egp('0'), ' ', $r->version))->toThrow(ReasonRequired::class)
        ->and($svc->setKeptAmount(actor(), $r, egp('0'), 'تنازل', $r->version))->kept_amount->piasters->toBe(0)->kept_reason->toBe('تنازل');
});

it('refuses to move money away that is recorded as kept', function () {
    $s = season();
    [$r, $other] = [reservation($s, customer()), reservation($s, customer('01012345678'))];
    $payment = pay($r->customer, $s, '1000', [[$r, '1000']]);
    $r = app(ReservationService::class)->cancel(actor(), $r, 'اعتذر');
    app(RefundService::class)->setKeptAmount(actor(), $r, egp('400'), 'مصاريف', $r->version);
    $svc = app(AllocationService::class);

    expect(fn () => $svc->moveMoney(actor(), $r, $other, egp('600.01'), 'نقل'))->toThrow(MoneyAlreadyUsed::class)
        ->and(fn () => $svc->void(actor(), $payment->activeAllocations->sole(), 'نقل'))->toThrow(MoneyAlreadyUsed::class)
        ->and($svc->moveMoney(actor(), $r, $other, egp('600'), 'نقل'))->toHaveCount(1);
});

it('asks before refunding the same amount twice on one day (A-21)', function () {
    $s = season();
    $r = reservation($s, customer());
    pay($r->customer, $s, '1000', [[$r, '1000']]);
    $svc = app(RefundService::class);
    $svc->refund(actor(), RefundData::forReservation($r, move('100'), 'جزء'), 'k1');

    expect(fn () => $svc->refund(actor(), RefundData::forReservation($r, move('100'), 'جزء'), 'k2'))->toThrow(PossibleDuplicate::class)
        ->and(fn () => $svc->refund(actor(), RefundData::forReservation($r, move('100'), ' '), 'k3', true))->toThrow(ReasonRequired::class);
});
