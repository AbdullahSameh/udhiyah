<?php

declare(strict_types=1);

use App\Domain\Farms\Cow;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\FinancialTransaction;

beforeEach(fn () => fakeTelegram());

it('adds a farm, its price, an order and a payment', function () {
    $u = linkedUser();
    account();
    $s = currentSeason();
    says($u, '/menu');
    taps($u, 'المزارع');
    taps($u, 'مزرعة جديدة');
    says($u, 'مزرعة النور');
    says($u, 'سعيد');
    taps($u, 'تأكيد');
    $f = Farm::sole();
    says($u, '/menu');
    taps($u, 'المزارع');
    taps($u, 'مزرعة النور');
    taps($u, 'سعر المزرعة للكيلو');
    says($u, '197');
    taps($u, 'تأكيد');
    says($u, '/menu');
    taps($u, 'المزارع');
    taps($u, 'مزرعة النور');
    taps($u, 'اتفاق جديد مع مزرعة');
    says($u, '٣');
    taps($u, 'تأكيد');
    $o = FarmOrder::sole();
    expect($o)->agreed_count->toBe(3)->farm_id->toBe($f->id)->season_id->toBe($s->id)->and($o->agreedPrice()->piasters)->toBe(19_700);
    says($u, $o->reference);
    taps($u, 'دفعة لمزرعة');
    says($u, '1,000');
    taps($u, 'نقدي');
    taps($u, 'تأكيد');
    expect(balances()->farmOrderPaid($o)->piasters)->toBe(100_000)->and(FinancialTransaction::sole()->farm_id)->toBe($f->id);
});

it('registers a cow, weighs it and shows what the weight changes', function () {
    $u = linkedUser();
    $s = currentSeason(priceEgp: '200', feeEgp: '5,000');
    $o = farmOrder($s, 2, '197');
    says($u, $o->reference);
    taps($u, 'تسجيل بقرة');
    taps($u, 'تأكيد');
    $c = Cow::sole();
    $r = reservation($s, customer());
    seat($s, [$r], $c);
    says($u, $c->reference);
    taps($u, 'تسجيل الوزن');
    says($u, '450 كيلو');
    expect(lastMessage($u))->toContain($r->reference, '23,750', $o->reference);
    taps($u, 'تأكيد');
    says($u, $c->reference);
    taps($u, 'تحديد رقم البقرة');
    says($u, 'A-7');
    taps($u, 'تأكيد');
    expect($c->fresh())->tag->toBe('A-7')->weight_kg->toDecimalString()->toBe('450.00');
    says($u, $o->reference);
    taps($u, 'الأبقار');
    taps($u, $c->reference);
    expect(lastMessage($u))->toContain('A-7', '450.00');
});

it('removes a cow and changes the agreed number', function () {
    $u = linkedUser();
    $o = farmOrder(currentSeason(), 2);
    $c = cow($o);
    says($u, $c->reference);
    taps($u, 'استبعاد البقرة');
    says($u, 'ماتت');
    taps($u, 'تأكيد');
    expect($c->fresh()->isRemoved())->toBeTrue();
    says($u, $c->reference);
    expect(implode(lastButtons($u)))->not->toContain('تسجيل الوزن');
    says($u, $o->reference);
    taps($u, 'تغيير العدد المتفق عليه');
    says($u, '1');
    says($u, 'ماتت واحدة');
    taps($u, 'تأكيد');
    expect($o->fresh()->agreed_count)->toBe(1);
});

it('plans, changes and removes an installment', function () {
    $u = linkedUser();
    $o = farmOrder(currentSeason());
    says($u, $o->reference);
    taps($u, 'إضافة قسط مخطط');
    taps($u, 'تعديل');
    taps($u, 'المبلغ');
    says($u, '20,000');
    taps($u, 'تعديل');
    taps($u, 'تاريخ الاستحقاق');
    says($u, '1/5/2027');
    taps($u, 'تأكيد');
    expect(FarmInstallment::sole())->planned_amount->piasters->toBe(2_000_000)->due_on->toDateString()->toBe('2027-05-01')
        ->and(lastMessage($u))->toContain('20,000', '2027-05-01');
    says($u, $o->reference);
    taps($u, 'تعديل القسط');
    taps($u, 'تعديل');
    taps($u, 'المبلغ');
    says($u, '25,000');
    taps($u, 'تأكيد');
    expect(FarmInstallment::sole()->planned_amount->piasters)->toBe(2_500_000);
    says($u, $o->reference);
    taps($u, 'حذف القسط');
    taps($u, 'تأكيد');
    expect(FarmInstallment::count())->toBe(0);
});

it('shows an overpaid order as overpaid and never as a negative amount (AC-53)', function () {
    $u = linkedUser();
    $s = currentSeason();
    $o = farmOrder($s, 1, '197');
    cow($o, '450');
    $second = FarmOrder::create(['season_id' => $s->id, 'farm_id' => $o->farm_id, 'agreed_count' => 1, 'version' => 1]);
    payFarm($o->farm, $s, '89,550', [[$o, '89,550']]);
    says($u, $o->reference);
    expect(lastMessage($u))->toContain('مدفوع بالزيادة 900')->not->toContain('-900');
    taps($u, 'نقل مبلغ');
    taps($u, $second->reference);
    says($u, '900');
    says($u, 'زيادة');
    taps($u, 'تأكيد');
    expect(balances()->farmOrderPaid($second)->piasters)->toBe(90_000);
});
