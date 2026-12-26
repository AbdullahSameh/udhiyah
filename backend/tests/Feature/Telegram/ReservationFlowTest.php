<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Reservations\ReservationStatus;

beforeEach(fn () => fakeTelegram());

it('cancels, keeps 1,250 and refunds 8,750 (AC-50, AC-51)', function () {
    $u = linkedUser();
    account();
    $s = currentSeason();
    $r = reservation($s, customer());
    pay($r->customer, $s, '10,000', [[$r, '10,000']]);
    says($u, $r->reference);
    taps($u, 'إلغاء الحجز');
    says($u, 'اعتذر');
    taps($u, 'تأكيد');
    expect($r->fresh()->status)->toBe(ReservationStatus::Cancelled)->and(lastMessage($u))->toContain('10,000')
        ->and(lastButtons($u))->toContain('رد مبلغ', 'نقل مبلغ', 'تحديد المبلغ المحتفظ به', 'تركه رصيدًا');
    taps($u, 'تحديد المبلغ المحتفظ به');
    says($u, '1250');
    says($u, 'مصاريف');
    taps($u, 'تأكيد');
    taps($u, 'رد مبلغ');
    says($u, '8751');
    taps($u, 'نقدي');
    says($u, 'رد الباقي');
    taps($u, 'تأكيد');
    expect(FinancialTransaction::count())->toBe(1)->and(lastMessage($u))->toContain('8,750');
    taps($u, 'تعديل');
    taps($u, 'المبلغ');
    says($u, '8,750');
    taps($u, 'تأكيد');
    expect(lastMessage($u))->toContain('لا يوجد مبلغ مستحق')->and(balances()->available($r->fresh())->piasters)->toBe(0);
});

it('offers nothing about money after cancelling a reservation without any (D-27)', function () {
    $u = linkedUser();
    $r = reservation(currentSeason(), customer());
    says($u, $r->reference);
    taps($u, 'إلغاء الحجز');
    says($u, 'اعتذر');
    taps($u, 'تأكيد');
    expect(implode(lastButtons($u)))->not->toContain('رد مبلغ', 'نقل مبلغ', 'محتفظ', 'رصيد');
});

it('leaves the credit when the user says so', function () {
    $u = linkedUser();
    $s = currentSeason();
    $r = reservation($s, customer());
    pay($r->customer, $s, '10,000', [[$r, '10,000']]);
    says($u, $r->reference);
    taps($u, 'إلغاء الحجز');
    says($u, 'اعتذر');
    taps($u, 'تأكيد');
    taps($u, 'تركه رصيدًا');
    expect(lastMessage($u))->toContain($r->reference, '10,000')->and(FinancialTransaction::count())->toBe(1);
});

it('changes the share, the details and the group', function () {
    $u = linkedUser();
    $s = currentSeason();
    $r = reservation($s, customer());
    $g = group($s);
    says($u, $r->reference);
    taps($u, 'تغيير الحصة');
    taps($u, '1/2');
    says($u, 'طلب');
    taps($u, 'تأكيد');
    says($u, $r->reference);
    taps($u, 'تعديل بيانات الحجز');
    taps($u, 'تعديل');
    taps($u, 'بالنيابة عن');
    says($u, 'والده');
    taps($u, 'تأكيد');
    says($u, $r->reference);
    taps($u, 'إضافة حجز إلى مجموعة');
    taps($u, $g->reference);
    taps($u, 'تأكيد');
    expect($r->fresh())->share_units->toBe(210)->beneficiary_name->toBe('والده')->activeMembership->group_id->toBe($g->id);
    says($u, $r->reference);
    expect(implode(lastButtons($u)))->toContain($g->reference)->not->toContain('إضافة حجز إلى مجموعة');
});

it('takes a payment for one reservation from its page', function () {
    $u = linkedUser();
    account();
    $s = currentSeason();
    [$a, $b] = [reservation($s, customer()), reservation($s, Customer::sole(), '1/7')];
    says($u, $b->reference);
    taps($u, 'دفعة واردة');
    says($u, '1000');
    taps($u, 'نقدي');
    taps($u, 'تأكيد');
    expect(balances()->reservationNetPaid($b)->piasters)->toBe(100_000)->and(balances()->reservationNetPaid($a)->piasters)->toBe(0);
});

it('moves money to another reservation', function () {
    $u = linkedUser();
    $s = currentSeason();
    [$a, $b] = [reservation($s, customer()), reservation($s, customer('01012345678', 'محمود'))];
    pay($a->customer, $s, '1,000', [[$a, '1,000']]);
    says($u, $a->reference);
    taps($u, 'نقل مبلغ');
    expect(implode(lastButtons($u)))->not->toContain($a->reference);
    taps($u, $b->reference);
    says($u, '400');
    says($u, 'اتفقا');
    taps($u, 'تأكيد');
    expect(balances()->reservationNetPaid($b)->piasters)->toBe(40_000);
});
