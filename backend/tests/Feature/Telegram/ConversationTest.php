<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\SeasonService;
use App\Models\User;
use App\Telegram\Conversation\CallbackData;
use App\Telegram\Conversation\DraftAction;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxOperation;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;

beforeEach(fn () => fakeTelegram());

it('records a payment step by step without AI (AC-29)', function () {
    $u = linkedUser();
    $s = currentSeason();
    $r = reservation($s, customer());
    account('الخزنة');
    account('البنك');
    says($u, '/menu');
    taps($u, 'دفعة واردة');
    says($u, '٠١١١٢٣٤٥٦٧٨');
    says($u, '5,000');
    taps($u, 'نقدي');
    taps($u, 'الخزنة');
    expect(lastMessage($u))->toContain('أحمد محمد', '5,000', $r->reference)->and(lastButtons($u))->toBe(['تأكيد', 'تعديل', 'إلغاء'])
        ->and(FinancialTransaction::count())->toBe(0);
    taps($u, 'تأكيد');
    expect(lastMessage($u))->toContain('تم الحفظ', FinancialTransaction::sole()->reference, 'غير محدد')
        ->and(balances()->reservationNetPaid($r)->piasters)->toBe(500_000);
});

/** A payment card that only waits for [تأكيد]. */
function paymentCard(User $u, string $amount = '5,000', string $phone = '01112345678'): void
{
    says($u, '/menu');
    taps($u, 'دفعة واردة');
    says($u, $phone);
    says($u, $amount);
    taps($u, 'نقدي');
}

it('saves once for a double tap and a repeated update (AC-20)', function () {
    $u = linkedUser();
    account();
    reservation(currentSeason(), customer());
    paymentCard($u);
    $confirm = buttons($u)['تأكيد'];
    presses($u, $confirm);
    receive(TelegramUpdate::query()->orderByDesc('id')->first()->payload + ['update_id' => (int) TelegramUpdate::max('update_id')]);
    presses($u, $confirm);
    expect(FinancialTransaction::count())->toBe(1)->and(lastMessage($u))->toContain('تم الحفظ', FinancialTransaction::sole()->reference)
        ->and(OutboxMessage::where('operation', OutboxOperation::Answer)->pluck('dedupe_key')->unique()->count())->toBe(OutboxMessage::where('operation', OutboxOperation::Answer)->count());
});

it('edits any field and saves nothing until confirmed (AC-22)', function () {
    $u = linkedUser();
    account();
    reservation(currentSeason(), customer());
    paymentCard($u);
    $old = buttons($u)['تأكيد'];
    taps($u, 'تعديل');
    expect(lastButtons($u))->toContain('المبلغ', 'التاريخ', 'من سلّم المبلغ');
    taps($u, 'المبلغ');
    says($u, '6000');
    expect(lastMessage($u))->toContain('6,000');
    presses($u, $old);
    expect(lastMessage($u))->toContain('قديمة', '6,000')->and(FinancialTransaction::count())->toBe(0);
    taps($u, 'تأكيد');
    expect(FinancialTransaction::sole()->amount->piasters)->toBe(600_000);
});

it('goes back from the list of fields without a change', function () {
    $u = linkedUser();
    account();
    reservation(currentSeason(), customer());
    paymentCard($u);
    $version = OperationDraft::sole()->version;
    taps($u, 'تعديل');
    taps($u, 'رجوع');
    expect(lastButtons($u))->toBe(['تأكيد', 'تعديل', 'إلغاء'])->and(OperationDraft::sole()->version)->toBe($version);
});

it('shows the card again when the panel changed the draft', function () {
    $u = linkedUser();
    account();
    reservation(currentSeason(), customer());
    paymentCard($u);
    $d = OperationDraft::sole();
    app(DraftService::class)->answer(actor(), $d, ['amount' => 700_000], $d->version);
    taps($u, 'تأكيد');
    expect(FinancialTransaction::count())->toBe(0)->and(lastMessage($u))->toContain('7,000');
    taps($u, 'تأكيد');
    expect(FinancialTransaction::sole()->amount->piasters)->toBe(700_000);
});

it('does not write a typed answer over what someone else changed meanwhile', function () {
    $u = linkedUser();
    account();
    reservation(currentSeason(), customer());
    paymentCard($u);
    taps($u, 'تعديل');
    taps($u, 'المبلغ');
    $d = OperationDraft::sole();
    app(DraftService::class)->answer(actor(), $d, ['amount' => 700_000], $d->version);
    says($u, '6000');
    expect(OperationDraft::sole()->given()->money('amount')->piasters)->toBe(700_000)->and(lastMessage($u))->toContain('7,000', 'تغيّرت');
});

it('shows a payment that the database says may be a duplicate, and saves it only after a second yes (A-37)', function () {
    $u = linkedUser();
    $a = account();
    $r = reservation($s = currentSeason(), customer());
    $first = pay($r->customer, $s, '5,000', [[$r, '5,000']], $a);
    paymentCard($u);
    taps($u, 'تأكيد');
    expect(lastMessage($u))->toContain($first->reference)->and(FinancialTransaction::count())->toBe(1);
    taps($u, 'رجوع');
    expect(lastButtons($u))->toBe(['تأكيد', 'تعديل', 'إلغاء']);
    taps($u, 'تأكيد');
    taps($u, 'نعم، عملية مختلفة');
    expect(FinancialTransaction::count())->toBe(2);
});

it('asks which reservation, and splits the amount over several', function () {
    $u = linkedUser();
    account();
    $s = currentSeason();
    [$a, $b] = [reservation($s, customer()), reservation($s, Customer::sole(), '1/7')];
    $other = reservation($s, customer('01012345678', 'محمود'));
    paymentCard($u);
    expect(lastButtons($u))->toContain('رصيد للعميل', 'تقسيم المبلغ')
        ->and(implode(lastButtons($u)))->toContain($a->reference, $b->reference)->not->toContain($other->reference);
    taps($u, 'تقسيم المبلغ');
    taps($u, $a->reference);
    says($u, '2,000');
    says($u, 'محمود');
    says($u, '9,000');
    expect(lastMessage($u))->toContain('3,000'); // more than what is left: asked again
    says($u, '1,000');
    taps($u, 'رصيد');
    expect(lastMessage($u))->toContain($a->reference, $other->reference, '2,000', '1,000');
    taps($u, 'تأكيد');
    expect(balances()->reservationNetPaid($a)->piasters)->toBe(200_000)->and(balances()->reservationNetPaid($other)->piasters)->toBe(100_000)
        ->and(balances()->customerCredit($a->customer_id, $s->id)->piasters)->toBe(200_000);
});

it('books and creates the customer step by step', function () {
    $u = linkedUser();
    currentSeason();
    says($u, '/start');
    taps($u, 'حجز جديد');
    says($u, 'علي حسن');
    expect(lastMessage($u))->toContain('رقم');
    says($u, '01012345678');
    taps($u, '1/4');
    taps($u, 'لا');
    expect(lastMessage($u))->toContain('علي حسن', '1/4', 'عميل جديد')->and(Customer::count())->toBe(0);
    taps($u, 'تأكيد');
    expect(Reservation::sole())->share_units->toBe(105)->and(lastMessage($u))->toContain(Reservation::sole()->reference);
});

it('chooses between customers with a similar name', function () {
    $u = linkedUser();
    account();
    currentSeason();
    [, $b] = [customer(), customer('01012345678', 'أحمد محمود')];
    says($u, '/menu');
    taps($u, 'دفعة واردة');
    says($u, 'أحمد');
    expect(implode(lastButtons($u)))->toContain('أحمد محمد', 'أحمد محمود', 'عميل جديد');
    taps($u, 'أحمد محمود');
    expect(OperationDraft::sole()->given()->id('payer'))->toBe($b->id);
});

it('asks for a number when it is missing or wrong, and never guesses (AC-17)', function () {
    $u = linkedUser();
    account();
    currentSeason();
    says($u, '/menu');
    taps($u, 'دفعة واردة');
    says($u, '011123456789');
    expect(lastMessage($u))->toContain('011123456789')->and(OperationDraft::sole()->given()->has('payer'))->toBeFalse();
    says($u, 'علي حسن');
    expect(lastMessage($u))->toContain('رقم')->and(Customer::count())->toBe(0);
});

it('shows both names and keeps the saved one (AC-16)', function () {
    $u = linkedUser();
    account();
    currentSeason();
    customer();
    $d = app(DraftService::class)->open(actor($u), DraftType::CustomerPayment, ['payer' => ['phones' => ['01112345678'], 'name' => 'سيد علي'], ...paid(500_000)]);
    presses($u, CallbackData::draft(DraftAction::View, $d)->encode());
    expect(lastMessage($u))->toContain('أحمد محمد', 'سيد علي');
    taps($u, 'تأكيد');
    expect(Customer::sole()->name)->toBe('أحمد محمد');
});

it('asks which customer when the numbers belong to two (AC-16)', function () {
    $u = linkedUser();
    account();
    currentSeason();
    [$a, $b] = [customer(), customer('01012345678', 'محمود')];
    $d = app(DraftService::class)->open(actor($u), DraftType::CustomerPayment, ['payer' => ['phones' => ['01112345678', '01012345678'], 'name' => 'أحمد محمد'], ...paid(500_000)]);
    presses($u, CallbackData::draft(DraftAction::View, $d)->encode());
    expect(implode(lastButtons($u)))->toContain('أحمد محمد', 'محمود');
    taps($u, 'محمود');
    expect(OperationDraft::sole()->given()->id('payer'))->toBe($b->id);
});

it('forgets the question after 60 minutes and keeps the operation (A-31)', function () {
    $u = linkedUser();
    account();
    currentSeason();
    customer();
    says($u, '/menu');
    taps($u, 'دفعة واردة');
    says($u, '01112345678');
    $this->travel(61)->minutes();
    says($u, '5000');
    expect(OperationDraft::query()->orderBy('id')->first())->state->toBe(DraftState::Pending)->given()->has('amount')->toBeFalse();
});

it('forgets the question with /cancel and cancels with the button', function () {
    $u = linkedUser();
    account();
    currentSeason();
    says($u, '/menu');
    taps($u, 'دفعة واردة');
    says($u, '/cancel');
    expect(OperationDraft::sole()->state)->toBe(DraftState::Pending);
    says($u, '/menu');
    taps($u, 'مصروف');
    taps($u, 'إلغاء');
    expect(OperationDraft::query()->orderByDesc('id')->first()->state)->toBe(DraftState::Cancelled);
});

it('starts one operation for a double tap in the menu', function () {
    $u = linkedUser();
    currentSeason();
    says($u, '/menu');
    $button = buttons($u)['مصروف'];
    presses($u, $button);
    presses($u, $button);
    expect(OperationDraft::count())->toBe(1);
});

it('says that a changed message changes nothing', function () {
    $u = linkedUser();
    $id = nextUpdateId();
    $update = messageUpdate($id, 'x', $u->telegramLink->telegram_user_id);
    receive(['update_id' => $id, 'edited_message' => $update['message']]);
    expect(lastMessage($u))->toContain('تعديل الرسالة لا يغيّر شيئًا');
});

it('ignores a made-up button', function () {
    $u = linkedUser();
    account();
    $s = currentSeason();
    reservation($s, customer());
    paymentCard($u);
    $d = OperationDraft::sole();
    $foreign = reservation(season(2028), customer('01012345678', 'محمود'));
    foreach (['nonsense', "1|d|a|{$d->id}|{$d->version}|lines:r{$foreign->id}", "1|d|a|{$d->id}|{$d->version}|nothing:1", "1|d|a|{$d->id}|{$d->version}|payer:999999", '1|d|c|999999|1|', '1|s|cus|999999|0', '1|n|group_remove_member|member|999999'] as $data) {
        presses($u, $data);
    }
    expect(OperationDraft::findOrFail($d->id)->answers)->toEqual($d->answers)->and(FinancialTransaction::count())->toBe(0)
        ->and(TelegramUpdate::where('status', '<>', UpdateStatus::Processed)->count())->toBe(0);
});

it('works on in an open season when the current one is closed (A-38)', function () {
    $u = linkedUser();
    account();
    $s = currentSeason();
    $open = season(2028);
    app(SeasonService::class)->close(actor(), $s, 'انتهى');
    says($u, '/menu');
    expect(lastMessage($u))->toContain($s->name, 'مغلق');
    taps($u, 'مصروف');
    taps($u, $open->name);
    expect(OperationDraft::sole()->season_id)->toBe($open->id);
});

it('never saves a part of the amount that was typed (Review Focus 1)', function () {
    $u = linkedUser();
    account();
    currentSeason();
    says($u, '/menu');
    taps($u, 'مصروف');
    taps($u, 'الذبح');
    foreach (['5 آلاف ونص', 'خمسة آلاف و500', '5 500', '011123456', '5000 لأحمد'] as $unclear) {
        says($u, $unclear);
        expect(OperationDraft::sole()->given()->has('amount'))->toBeFalse($unclear);
    }
    says($u, '50 000');
    expect(OperationDraft::sole()->given()->int('amount'))->toBe(5_000_000);
});

it('records a payment for a reservation or order of another open season (A-38)', function () {
    $u = linkedUser();
    account();
    $old = currentSeason();
    $r = reservation($old, customer());
    $o = farmOrder($old);
    app(SeasonService::class)->setCurrent(actor(), season(2028));
    says($u, $r->reference);
    taps($u, 'دفعة واردة');
    says($u, '1000');
    taps($u, 'نقدي');
    expect(lastMessage($u))->toContain($old->name, 'هذا ليس الموسم الحالي');
    taps($u, 'تأكيد');
    says($u, $o->reference);
    taps($u, 'دفعة لمزرعة');
    says($u, '700');
    taps($u, 'نقدي');
    taps($u, 'تأكيد');
    expect(balances()->reservationNetPaid($r)->piasters)->toBe(100_000)->and(balances()->farmOrderPaid($o)->piasters)->toBe(70_000)
        ->and(FinancialTransaction::where('season_id', $old->id)->count())->toBe(2);
});

it('keeps a message without a kind in the season it arrived in (A-38)', function () {
    $u = linkedUser();
    account();
    $old = currentSeason();
    says($u, 'أحمد محمد 01112345678 5000');
    says($u, 'محمود 01012345678 700');
    $new = season(2028);
    app(SeasonService::class)->setCurrent(actor(), $new);
    expect(app(SeasonService::class)->review($old)->unfinishedDrafts)->toBe(2)->and(app(SeasonService::class)->review($new)->unfinishedDrafts)->toBe(0);
    taps($u, 'دفعة واردة');
    expect(OperationDraft::query()->orderByDesc('id')->first()->season_id)->toBe($old->id);

    app(SeasonService::class)->close(actor(), $old->fresh(), 'انتهى');
    says($u, '/menu');
    says($u, OperationDraft::query()->orderBy('id')->first()->reference);
    taps($u, 'دفعة واردة');
    expect(OperationDraft::query()->orderBy('id')->first()->season_id)->toBeNull();
    taps($u, $new->name);
    expect(OperationDraft::query()->orderBy('id')->first()->season_id)->toBe($new->id);
});

it('gives the rest of a split no more than what remains (A-36)', function () {
    $u = linkedUser();
    account();
    $s = currentSeason(priceEgp: '200', feeEgp: '5,000');
    $r = finalReservation($s);
    reservation($s, $r->customer, '1/7');
    says($u, $r->customer->reference);
    taps($u, 'دفعة واردة');
    says($u, '30,000');
    taps($u, 'نقدي');
    taps($u, 'تقسيم المبلغ');
    taps($u, $r->reference);
    expect(implode(lastButtons($u)))->toContain('23,750')->not->toContain('30,000');
    taps($u, '23,750');
    taps($u, 'الباقي يبقى رصيدًا');
    taps($u, 'تأكيد');
    expect(balances()->reservation($r->fresh())->balance()?->isZero())->toBeTrue()
        ->and(balances()->customerCredit($r->customer_id, $s->id)->piasters)->toBe(625_000);
});

it('shows the question again after a double tap on a button for a new number', function () {
    $u = linkedUser();
    account();
    currentSeason();
    says($u, '01212345678');
    $data = buttons($u)['دفعة واردة'];
    presses($u, $data);
    $question = lastMessage($u);
    presses($u, $data);
    expect(lastMessage($u))->toBe($question)->and(OperationDraft::count())->toBe(1);
});

it('asks nothing while the kinds are shown, and goes back to the card', function () {
    $u = linkedUser();
    account();
    currentSeason();
    says($u, 'علي 01012345678 دفع 700');
    $d = OperationDraft::query()->orderByDesc('id')->first();
    taps($u, 'نوع آخر');
    says($u, 'نقدي');
    expect($d->fresh()->given()->has('method'))->toBeFalse();
    says($u, $d->reference);
    taps($u, 'نوع آخر');
    taps($u, 'رجوع');
    expect(lastMessage($u))->toContain('دفعة واردة', 'طريقة الدفع')->and($d->fresh()->type)->toBe(DraftType::CustomerPayment);
});

it('says so when there is nothing to choose from', function () {
    $u = linkedUser();
    $g = group(currentSeason());
    says($u, $g->reference);
    taps($u, 'تخصيص بقرة');
    expect(lastMessage($u))->toContain('لا يوجد ما يمكن اختياره');
});
