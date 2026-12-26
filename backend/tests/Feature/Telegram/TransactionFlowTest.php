<?php

declare(strict_types=1);

use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\Receipt;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    fakeTelegram();
    Storage::fake('receipts');
});

it('corrects a payment and shows both transactions (AC-23)', function () {
    $u = linkedUser();
    $s = currentSeason();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '5,000', [[$r, '5,000']]);
    says($u, $tx->reference);
    taps($u, 'تصحيح معاملة');
    says($u, 'المبلغ خطأ');
    taps($u, 'تعديل');
    taps($u, 'المبلغ');
    says($u, '6,000');
    expect(lastMessage($u))->toContain('من 5,000 ج.م إلى 6,000 ج.م');
    taps($u, 'تأكيد');
    $new = $tx->fresh()->correctedBy;
    expect(balances()->reservationNetPaid($r)->piasters)->toBe(600_000)->and(lastMessage($u))->toContain($new->reference, $tx->reference);
    says($u, $tx->reference);
    expect(lastMessage($u))->toContain($new->reference)->and(implode(lastButtons($u)))->not->toContain('تصحيح معاملة', 'عكس معاملة');
});

it('splits a payment over reservations of two customers', function () {
    $u = linkedUser();
    account();
    $s = currentSeason();
    [$a, $b] = [reservation($s, customer()), reservation($s, customer('01012345678', 'محمود'))];
    says($u, $a->customer->reference);
    taps($u, 'دفعة واردة');
    says($u, '3,000');
    taps($u, 'نقدي');
    taps($u, 'تعديل');
    taps($u, 'توزيع المبلغ');
    taps($u, 'تقسيم المبلغ');
    taps($u, $a->reference);
    says($u, '1,000');
    says($u, '01012345678');
    taps($u, 'كل الباقي');
    taps($u, 'تأكيد');
    expect(balances()->reservationNetPaid($a)->piasters)->toBe(100_000)->and(balances()->reservationNetPaid($b)->piasters)->toBe(200_000)
        ->and(FinancialTransaction::count())->toBe(1);
});

it('puts credit on a reservation and takes it off again', function () {
    $u = linkedUser();
    $s = currentSeason();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '1,000');
    says($u, $tx->reference);
    taps($u, 'توزيع المبلغ على حجز أو اتفاق');
    taps($u, $r->reference);
    taps($u, 'تأكيد');
    expect(balances()->reservationNetPaid($r)->piasters)->toBe(100_000);
    says($u, $tx->reference);
    taps($u, 'سحب المبلغ');
    if (in_array('تأكيد', lastButtons($u), true) === false) {
        says($u, 'خطأ');
    }
    taps($u, 'تأكيد');
    expect(balances()->reservationNetPaid($r)->piasters)->toBe(0);
});

it('reverses a payment that never happened', function () {
    $u = linkedUser();
    $tx = pay(customer(), currentSeason(), '1,000');
    says($u, $tx->reference);
    taps($u, 'عكس معاملة');
    says($u, 'لم يحدث');
    taps($u, 'تأكيد');
    expect($tx->fresh()->isReversed())->toBeTrue()->and(lastMessage($u))->toContain($tx->reference);
});

it('adds a receipt to a saved transaction', function () {
    $u = linkedUser();
    $tx = pay(customer(), currentSeason(), '1,000');
    says($u, $tx->reference);
    taps($u, 'إرفاق إيصال');
    says($u, 'هذا هو');
    expect(lastMessage($u))->toContain('أرسل صورة');
    sendsPhoto($u, jpeg());
    taps($u, 'تأكيد');
    expect(Receipt::sole()->transaction_id)->toBe($tx->id);
});

it('asks again what a payment covers when its customer was wrong', function () {
    $u = linkedUser();
    $s = currentSeason();
    $r = reservation($s, customer());
    $right = reservation($s, customer('01012345678', 'محمود'));
    $tx = pay($r->customer, $s, '5,000', [[$r, '5,000']]);
    says($u, $tx->reference);
    taps($u, 'تصحيح معاملة');
    says($u, 'العميل خطأ');
    taps($u, 'تعديل');
    taps($u, 'العميل');
    says($u, '01012345678');
    expect(lastButtons($u))->not->toContain('تأكيد');
    taps($u, $right->reference);
    taps($u, 'تأكيد');
    expect(balances()->reservationNetPaid($r)->piasters)->toBe(0)->and(balances()->reservationNetPaid($right)->piasters)->toBe(500_000);
});

it('shows what remains on the reservation that credit is put on', function () {
    $u = linkedUser();
    $s = currentSeason(priceEgp: '200', feeEgp: '5,000');
    $r = finalReservation($s);
    $tx = pay($r->customer, $s, '30,000');
    says($u, $tx->reference);
    taps($u, 'توزيع المبلغ على حجز أو اتفاق');
    taps($u, $r->reference);
    expect(lastMessage($u))->toContain('23,750');
});
