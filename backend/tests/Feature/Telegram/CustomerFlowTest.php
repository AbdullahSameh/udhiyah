<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerPhone;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\SeasonService;

beforeEach(fn () => fakeTelegram());

it('opens the same customer by either number and by reference (AC-11, AC-60)', function () {
    $u = linkedUser();
    currentSeason();
    $c = customer('01112345678', 'أحمد محمد', '01012345678');
    foreach (['01112345678', '٠١٠١٢٣٤٥٦٧٨', '+20 111 234 5678', $c->reference, "cus {$c->id}", 'أحمد محمد', 'احمد'] as $text) {
        says($u, $text);
        expect(lastMessage($u))->toContain($c->reference, '01112345678', '01012345678');
    }
    expect(OperationDraft::count())->toBe(0);
});

it('lists several customers, and offers to add an unknown number', function () {
    $u = linkedUser();
    account();
    currentSeason();
    customer();
    customer('01012345678', 'أحمد علي');
    says($u, 'أحمد');
    expect(lastButtons($u))->toHaveCount(3); // two customers and the menu
    taps($u, 'أحمد علي');
    expect(lastMessage($u))->toContain('01012345678');

    says($u, 'محمود 01212345678');
    expect(lastButtons($u))->toContain('حجز جديد', 'دفعة واردة', 'عميل جديد')->and(OperationDraft::count())->toBe(0);
    taps($u, 'عميل جديد');
    taps($u, 'تأكيد');
    expect(Customer::where('name', 'محمود')->sole()->primaryPhone->local())->toBe('01212345678');
    says($u, '011123456789');
    expect(lastMessage($u))->toContain('011123456789');
});

it('shows what a customer owes, and names the missing fee instead of a remaining amount (D-19)', function () {
    $u = linkedUser();
    $s = currentSeason(priceEgp: '200');
    $r = finalReservation($s);
    says($u, $r->reference);
    expect(lastMessage($u))->toContain('رسوم الذبح لم تُحدد بعد', '22,500')->not->toContain('المتبقي');
    says($u, $r->customer->reference);
    taps($u, 'الحجوزات');
    expect(implode(lastButtons($u)))->toContain($r->reference);
});

it('renames, adds, changes and removes numbers, and writes notes', function () {
    $u = linkedUser();
    currentSeason();
    $c = customer();
    $change = function (string $button, array $steps) use ($u, $c) {
        says($u, $c->reference);
        taps($u, $button);
        foreach ($steps as $step) {
            str_starts_with($step, '*') ? taps($u, substr($step, 1)) : says($u, $step);
        }
        taps($u, 'تأكيد');
        expect(lastMessage($u))->toContain('تم الحفظ');
    };
    $change('تعديل اسم العميل', ['أحمد محمد علي', 'الاسم الكامل']);
    $change('إضافة رقم', ['01012345678']);
    $change('تغيير الرقم الأساسي', ['*01012345678']);
    $change('حذف الرقم', ['*01112345678', 'غيّر رقمه']);
    says($u, $c->reference);
    taps($u, 'ملاحظات العميل');
    taps($u, 'تعديل');
    taps($u, 'ملاحظات');
    says($u, 'يفضل المساء');
    taps($u, 'تأكيد');
    expect($c->fresh())->name->toBe('أحمد محمد علي')->notes->toBe('يفضل المساء')->and($c->phones()->pluck('phone_e164')->all())->toBe(['+201012345678']);
});

it('offers the second number after saving and links nothing by itself', function () {
    $u = linkedUser();
    account();
    currentSeason();
    customer();
    says($u, 'أحمد محمد 01112345678 01012345678 دفع 5000 كاش');
    taps($u, 'تأكيد');
    expect(CustomerPhone::count())->toBe(1);
    taps($u, 'إضافة الرقم');
    expect(CustomerPhone::count())->toBe(1);
    taps($u, 'تأكيد');
    expect(CustomerPhone::count())->toBe(2)->and(Customer::count())->toBe(1);
});

it('moves through a list of 20 reservations, 8 at a time', function () {
    $u = linkedUser();
    $s = currentSeason();
    $c = customer();
    foreach (range(1, 20) as $i) {
        reservation($s, $c, '1/7');
    }
    says($u, $c->reference);
    taps($u, 'الحجوزات');
    $first = array_filter(lastButtons($u), fn ($b) => str_contains($b, 'RES-'));
    expect($first)->toHaveCount(8)->and(lastButtons($u))->toContain('التالي')->not->toContain('السابق');
    taps($u, 'التالي');
    taps($u, 'التالي');
    expect(array_filter(lastButtons($u), fn ($b) => str_contains($b, 'RES-')))->toHaveCount(4)->and(lastButtons($u))->toContain('السابق')->not->toContain('التالي');
    taps($u, Reservation::query()->orderByDesc('id')->first()->reference);
    expect(lastMessage($u))->toContain(Reservation::query()->orderByDesc('id')->first()->reference);
});

it('starts an operation of this customer from their page', function () {
    $u = linkedUser();
    account();
    $s = currentSeason();
    $c = customer();
    pay($c, $s, '700');
    says($u, $c->reference);
    taps($u, 'رد الرصيد');
    expect(OperationDraft::sole())->type->toBe(DraftType::Refund)->given()->int('reservation')->toBe(0);
    says($u, '/menu'); // leaves the question
    says($u, $c->reference);
    taps($u, 'حجز جديد');
    expect(OperationDraft::query()->orderByDesc('id')->first()->given()->id('customer'))->toBe($c->id);
});

it('hides changes in a closed season and still shows the records', function () {
    $u = linkedUser();
    account();
    $s = currentSeason();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '1,000', [[$r, '1,000']]);
    app(SeasonService::class)->close(actor(), $s, 'انتهى');
    says($u, $r->reference);
    expect(lastMessage($u))->toContain('1,000')->and(implode(lastButtons($u)))->not->toContain('تغيير الحصة', 'إلغاء الحجز', 'رد مبلغ', 'دفعة');
    says($u, $tx->reference);
    expect(implode(lastButtons($u)))->not->toContain('تصحيح', 'عكس', 'إيصال');
});
