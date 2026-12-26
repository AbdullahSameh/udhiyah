<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;

beforeEach(fn () => fakeTelegram());

it('creates the customer from the first message and knows them in the second (AC-57)', function () {
    $u = linkedUser();
    currentSeason();
    account();
    says($u, 'أحمد محمد 01112345678 دفع 5,000');
    taps($u, 'إلغاء');
    expect(Customer::count())->toBe(0);
    says($u, 'أحمد محمد 01112345678 دفع 5,000');
    taps($u, 'نقدي');
    taps($u, 'تأكيد');
    says($u, 'أحمد محمد +20 111 234 5678 دفع 3,000');
    taps($u, 'نقدي');
    taps($u, 'تأكيد');
    expect(Customer::count())->toBe(1)->and(balances()->customerCredit(Customer::sole()->id, Season::sole()->id)->piasters)->toBe(800_000)
        ->and(OperationDraft::query()->orderByDesc('id')->first()->source_text)->toBe('أحمد محمد +20 111 234 5678 دفع 3,000');
});

it('books and pays from one message', function () {
    $u = linkedUser();
    currentSeason();
    account();
    says($u, 'أحمد محمد 01112345678 حجز ربع عجل ودفع 5,000 جنيه إنستا باي');
    expect(lastButtons($u))->toBe(['تأكيد', 'تعديل', 'إلغاء', 'نوع آخر']);
    taps($u, 'تأكيد');
    expect(balances()->reservationNetPaid(Reservation::sole())->piasters)->toBe(500_000)->and(Reservation::sole()->share_units)->toBe(105);
});

it('does not take a new payment message as an answer (Review Focus 2)', function () {
    $u = linkedUser();
    account();
    currentSeason();
    says($u, 'علي 01012345678 حجز ربع');
    taps($u, 'تعديل');
    taps($u, 'بالنيابة عن');
    $first = OperationDraft::sole();
    says($u, 'أحمد محمد 01112345678 دفع 5,000');
    $second = OperationDraft::query()->orderByDesc('id')->first();
    expect(OperationDraft::count())->toBe(2)->and($first->fresh())->answers->toEqual($first->answers)->state->toBe(DraftState::NeedsReview)
        ->and($second->type)->toBe(DraftType::CustomerPayment)->and(lastMessage($u))->toContain('العمليات المعلقة');
    taps($u, 'رجوع للعملية السابقة');
    expect(lastMessage($u))->toContain('علي', '1/4');
});

it('asks for the kind when a farm or a refund is mentioned', function () {
    $u = linkedUser();
    account();
    currentSeason();
    farm();
    says($u, 'حولت 50 ألف لمزرعة الخير');
    expect(OperationDraft::sole()->type)->toBeNull()->and(lastMessage($u))->toContain('ما نوع العملية');
    taps($u, 'دفعة لمزرعة');
    taps($u, 'مزرعة الخير');
    taps($u, 'تحويل بنكي');
    taps($u, 'تأكيد');
    expect(FinancialTransaction::sole())->amount->piasters->toBe(5_000_000)->farm_id->not->toBeNull();
});

it('chooses another kind and keeps what was read', function () {
    $u = linkedUser();
    account();
    currentSeason();
    says($u, 'أحمد محمد 01112345678 دفع 5,000 كاش');
    taps($u, 'نوع آخر');
    taps($u, 'حجز جديد');
    taps($u, '1/4');
    expect(lastMessage($u))->toContain('أحمد محمد', '1/4', '5,000');
    taps($u, 'تأكيد');
    expect(balances()->reservationNetPaid(Reservation::sole())->piasters)->toBe(500_000);
});

it('asks which amount and says which number is wrong, and guesses neither', function () {
    $u = linkedUser();
    account();
    currentSeason();
    says($u, 'محمود 01012345678 دفع ٥ آلاف و500');
    expect(lastMessage($u))->toContain('المبلغ')->and(OperationDraft::sole()->given()->has('amount'))->toBeFalse();
    says($u, 'محمود 011123456789 دفع 5000');
    expect(lastMessage($u))->toContain('011123456789')->and(OperationDraft::query()->orderByDesc('id')->first()->given()->has('payer'))->toBeFalse();
});

it('reads 50 thousand and "دفع 5,000" as answers to the amount', function () {
    $u = linkedUser();
    account();
    currentSeason();
    says($u, '/menu');
    taps($u, 'مصروف');
    taps($u, 'الذبح');
    says($u, 'دفع 50 ألف');
    expect(OperationDraft::sole()->given()->int('amount'))->toBe(5_000_000);
});
