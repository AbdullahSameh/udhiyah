<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Seasons\SeasonService;
use App\Filament\Resources\OperationDrafts\OperationDraftResource;
use App\Filament\Resources\OperationDrafts\Pages\ListOperationDrafts;
use App\Filament\Resources\OperationDrafts\Pages\ViewOperationDraft;
use App\Presentation\ImpactLines;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

beforeEach(function () {
    fakeTelegram();
    Storage::fake('receipts');
});

function draftPage(OperationDraft $d): Testable
{
    return livewire(ViewOperationDraft::class, ['record' => $d->id]);
}

it('finishes in the panel what was started in Telegram', function () {
    $u = linkedUser();
    account();
    currentSeason();
    says($u, 'أحمد محمد 01112345678 دفع 5,000');
    $d = OperationDraft::sole();
    $this->actingAs($p = user());
    draftPage($d)->assertSee('أحمد محمد 01112345678 دفع 5,000')->assertActionHidden('confirm')
        ->callAction('complete', ['method' => 'cash'])->assertHasNoFormErrors();
    expect($d->fresh())->state->toBe(DraftState::NeedsReview)->updated_by_user_id->toBe($p->id);
    draftPage($d)->callAction('confirm')->assertHasNoFormErrors();
    expect($d->fresh())->state->toBe(DraftState::Posted)->created_by_user_id->toBe($u->id)->confirmed_by_user_id->toBe($p->id)
        ->and(FinancialTransaction::sole()->posted_by_user_id)->toBe($p->id);
    taps($u, 'نقدي'); // the old question in Telegram
    expect(lastMessage($u))->toContain('تم الحفظ', FinancialTransaction::sole()->reference)->and(FinancialTransaction::count())->toBe(1);
    draftPage($d->fresh())->assertSee(FinancialTransaction::sole()->reference)->assertActionHidden('complete')->assertActionHidden('confirm')->assertActionHidden('cancelDraft');
});

it('shows a wrong answer on its field and keeps nothing of the form', function () {
    $this->actingAs(user());
    account();
    currentSeason();
    $d = draft(DraftType::CustomerPayment);
    draftPage($d)->callAction('complete', ['payer_name' => 'علي', 'payer_phone' => '011123', 'amount' => '500'])->assertHasFormErrors(['payer_phone']);
    draftPage($d)->callAction('complete', ['payer_name' => 'علي', 'payer_phone' => '01112345678', 'amount' => 'كثير'])->assertHasFormErrors(['amount']);
    expect($d->fresh())->version->toBe(1)->and($d->fresh()->given()->has('payer'))->toBeFalse();
    draftPage($d)->callAction('complete', ['payer_name' => 'علي', 'payer_phone' => '01112345678', 'amount' => '500', 'method' => 'cash'])->assertHasNoFormErrors();
    expect(Customer::count())->toBe(0);
    draftPage($d)->callAction('confirm')->assertHasNoFormErrors();
    expect(Customer::sole()->name)->toBe('علي');
});

it('splits an amount and adds a receipt', function () {
    $this->actingAs(user());
    account();
    $s = currentSeason();
    [$a, $b] = [reservation($s, customer()), reservation($s, customer('01012345678', 'محمود'))];
    $d = draft(DraftType::CustomerPayment, ['payer' => $a->customer_id, 'amount' => '3,000', 'method' => 'cash']);
    draftPage($d)->callAction('complete', [
        'lines' => [['target' => "reservation:{$a->id}", 'amount' => '1,000'], ['target' => "reservation:{$b->id}", 'amount' => null]],
        'file' => UploadedFile::fake()->createWithContent('r.jpg', jpeg()),
    ])->assertHasNoFormErrors();
    draftPage($d)->callAction('confirm')->assertHasNoFormErrors();
    expect(balances()->reservationNetPaid($a)->piasters)->toBe(100_000)->and(balances()->reservationNetPaid($b)->piasters)->toBe(200_000)
        ->and(FinancialTransaction::sole()->receipts()->count())->toBe(1);
});

it('asks once before a payment that looks like another one', function () {
    $this->actingAs(user());
    account();
    $s = currentSeason();
    $c = customer();
    $answers = ['payer' => $c->id, 'amount' => '500', 'method' => 'cash'];
    draftPage(draft(DraftType::CustomerPayment, $answers))->callAction('confirm')->assertHasNoFormErrors();
    $page = draftPage(draft(DraftType::CustomerPayment, $answers));
    $page->callAction('confirm')->assertHasFormErrors(['accept_duplicate']);
    expect(FinancialTransaction::count())->toBe(1);
    $page->fillForm(['accept_duplicate' => true])->callMountedAction()->assertHasNoFormErrors();
    expect(FinancialTransaction::count())->toBe(2);
});

it('chooses the kind of a message and continues without its receipt', function () {
    $u = linkedUser();
    account();
    currentSeason();
    sendsPhoto($u, null, 'محمود 01012345678 حول 700 كاش لمزرعة');
    $d = OperationDraft::sole();
    $this->actingAs(user());
    draftPage($d)->callAction('chooseType', ['type' => 'customer_payment'])->assertHasNoFormErrors();
    expect($d->fresh())->type->toBe(DraftType::CustomerPayment)->given()->int('amount')->toBe(70_000);
    draftPage($d->fresh())->assertActionHidden('confirm')->callAction('withoutReceipt');
    draftPage($d->fresh())->assertActionVisible('confirm');
});

it('does not save a draft that changed after the page was opened', function () {
    $this->actingAs($p = user());
    account();
    currentSeason();
    $d = draft(DraftType::CustomerPayment, ['payer' => customer()->id, 'amount' => '500', 'method' => 'cash']);
    $page = draftPage($d)->mountAction('confirm');
    app(DraftService::class)->answer(actor(), $d, ['amount' => '900'], $d->version);
    $page->callMountedAction()->assertNotified();
    expect(FinancialTransaction::count())->toBe(0);
});

it('cannot change a saved or cancelled draft', function () {
    $this->actingAs(user());
    currentSeason();
    $d = draft(DraftType::GroupCreate);
    draftPage($d)->callAction('cancelDraft');
    expect($d->fresh()->state)->toBe(DraftState::Cancelled);
    $page = draftPage($d->fresh());
    foreach (['complete', 'confirm', 'cancelDraft', 'chooseType', 'withoutReceipt'] as $action) {
        $page->assertActionHidden($action);
    }
});

it('lists unfinished ones first, counts them and filters', function () {
    $this->actingAs(user());
    currentSeason();
    $open = draft(DraftType::GroupCreate);
    $saved = post(draft(DraftType::GroupCreate));
    livewire(ListOperationDrafts::class)->assertCanSeeTableRecords([$open, $saved], inOrder: true)
        ->filterTable('state', 'posted')->assertCanSeeTableRecords([$saved])->assertCanNotSeeTableRecords([$open]);
    expect(OperationDraftResource::getNavigationBadge())->toBe('1');
});

it('opens the form of every draft type', function (DraftType $type) {
    foreach (['ar', 'en'] as $locale) {
        $this->actingAs(user()->forceFill(['locale' => $locale]));
        app()->setLocale($locale);
        $s = season($locale === 'ar' ? 2027 : 2028, '200', $type === DraftType::SlaughterFee ? null : '5000');
        app(SeasonService::class)->setCurrent(actor(), $s);
        [$d] = $locale === 'ar' ? readyDraft($type, $s) : [draft($type)];
        $page = draftPage($d)->assertOk()->mountAction('complete')->assertOk();
        $fields = $page->instance()->getSchema('mountedActionSchema0')->getFlatFields(withHidden: true);
        foreach ($fields as $field) {
            $label = strip_tags((string) $field->getLabel());
            expect($label)->not->toBe('')->and(preg_match('/\p{Arabic}/u', $label) === 1)->toBe($locale === 'ar', $label);
        }
        // Sending the form as it is changes nothing.
        $page->callMountedAction()->assertHasNoFormErrors();
        expect($d->fresh()->version)->toBe($d->version);
    }
})->with(DraftType::cases());

it('counts unfinished operations before a season is closed', function () {
    app()->setLocale('ar');
    $s = currentSeason();
    draft(DraftType::GroupCreate);
    post(draft(DraftType::GroupCreate));
    $review = app(SeasonService::class)->review($s);
    expect($review->unfinishedDrafts)->toBe(1)->and(implode(ImpactLines::review($review)))->toContain('عمليات معلقة لم تُحفظ: 1');
});

it('leaves money as credit, also for a customer with reservations (A-36)', function (int $reservations) {
    $this->actingAs(user());
    account();
    $s = currentSeason();
    $c = customer();
    foreach (range(1, $reservations) as $i) {
        reservation($s, $c, '1/7');
    }
    $d = draft(DraftType::CustomerPayment, ['payer' => $c->id, 'amount' => '500', 'method' => 'cash']);
    draftPage($d)->callAction('complete', ['lines_none' => true])->assertHasNoFormErrors();
    draftPage($d->fresh())->callAction('confirm')->assertHasNoFormErrors();
    expect(balances()->customerCredit($c->id, $s->id)->piasters)->toBe(50_000);
})->with([1, 2]);

it('pays a farm on no order', function () {
    $this->actingAs(user());
    account();
    $s = currentSeason();
    $o = farmOrder($s);
    $d = draft(DraftType::FarmPayment, ['farm' => $o->farm_id, 'amount' => '500', 'method' => 'cash']);
    draftPage($d)->callAction('complete', ['lines_none' => true])->assertHasNoFormErrors();
    draftPage($d->fresh())->callAction('confirm')->assertHasNoFormErrors();
    expect(balances()->farmOrderPaid($o)->piasters)->toBe(0)->and(FinancialTransaction::count())->toBe(1);
});

it('completes an operation about a record far down the list', function () {
    $this->actingAs(user());
    $o = farmOrder(currentSeason(), 55);
    foreach (range(1, 55) as $i) {
        $cow = cow($o);
    }
    $d = draft(DraftType::CowWeight, ['cow' => $cow->id]);
    draftPage($d)->callAction('complete', ['weight' => '400'])->assertHasNoFormErrors();
    expect($d->fresh()->state)->toBe(DraftState::NeedsReview);
});

it('takes a decided line back when the money is left as credit', function () {
    $this->actingAs(user());
    account();
    $r = reservation(currentSeason(), customer());
    $d = draft(DraftType::CustomerPayment, ['payer' => $r->customer_id, 'amount' => '500', 'method' => 'cash', 'lines' => [['reservation' => $r->id, 'amount' => 20_000]]]);
    draftPage($d)->callAction('complete', ['lines_none' => true])->assertHasNoFormErrors();
    expect($d->fresh()->given()->lines('lines'))->toBe([]);
});
