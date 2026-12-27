<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Customers\Exceptions\InvalidPhone;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\Exceptions\DraftNotOpen;
use App\Domain\Drafts\Exceptions\InvalidAnswer;
use App\Domain\Drafts\Exceptions\StaleDraft;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Finance\AccountService;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\BusinessDate;
use App\Domain\Shared\Exceptions\SeasonClosed;
use App\Support\Exceptions\InvalidValue;

/** @return list<string> */
function asked(OperationDraft $d): array
{
    return array_map(fn (DraftField $f) => $f->name, app(DraftService::class)->missing($d));
}

function answer(OperationDraft $d, array $values): OperationDraft
{
    return app(DraftService::class)->answer(actor(), $d, $values, $d->version);
}

it('asks for what is missing, in order, and is ready without the optional ones', function () {
    $s = season();
    $d = draft(DraftType::CustomerPayment);
    expect($d)->state->toBe(DraftState::Pending)->season_id->toBe($s->id)->version->toBe(1)->and(asked($d))->toBe(['payer', 'amount', 'method', 'account']);

    $d = answer($d, ['payer' => '01112345678']);
    expect(asked($d))->toBe(['payer', 'amount', 'method', 'account'])->and($d->given()->customer('payer')?->ask)->toBe('name');
    $d = answer($d, ['payer' => 'أحمد محمد']);
    account();
    $d = answer($d, ['amount' => '٥,٠٠٠', 'method' => 'cash']);

    expect($d)->state->toBe(DraftState::NeedsReview)->version->toBe(4)
        ->and($d->given()->money('amount')?->piasters)->toBe(500_000)
        ->and($d->given()->date('date')?->toDateString())->toBe(BusinessDate::today()->toDateString())
        ->and($d->given()->customer('payer'))->name->toBe('أحمد محمد')->phones->toBe(['+201112345678']);
});

it('fills in the account only when there is one choice', function () {
    season();
    $a = account();
    expect(draft(DraftType::CustomerPayment)->given()->id('account'))->toBe($a->id);
    account('البنك');
    expect(draft(DraftType::CustomerPayment)->given()->id('account'))->toBeNull();
});

it('refuses a reservation of another season or an inactive account as an answer', function () {
    $s = season();
    $a = account();
    account('البنك');
    app(AccountService::class)->setActive(actor(), $a, false, $a->version);
    $other = reservation(season(2028), customer());
    $d = draft(DraftType::CustomerPayment, ['payer' => ['id' => $other->customer_id], 'amount' => 100]);

    expect(fn () => answer($d, ['lines' => [['reservation' => $other->id, 'amount' => null]]]))->toThrow(InvalidAnswer::class)
        ->and(fn () => answer($d, ['account' => $a->id]))->toThrow(InvalidAnswer::class)
        ->and(fn () => answer($d, ['method' => 'gold']))->toThrow(InvalidAnswer::class)
        ->and(fn () => answer($d, ['nothing' => 1]))->toThrow(InvalidAnswer::class)
        ->and(fn () => answer($d, ['payer' => ['id' => 999]]))->toThrow(InvalidAnswer::class)
        ->and(fn () => answer($d, ['amount' => 0]))->toThrow(InvalidValue::class)
        ->and(fn () => answer($d, ['payer' => '0111234567']))->toThrow(InvalidPhone::class)
        ->and($d->fresh()->version)->toBe($d->version)->and($s->id)->toBe($d->season_id);
});

it('drops the chosen reservations when the customer changes', function () {
    $s = season();
    [$a, $b] = [reservation($s, customer()), customer('01012345678')];
    $d = draft(DraftType::CustomerPayment, ['payer' => ['id' => $a->customer_id], ...paid(100_000), 'lines' => [['reservation' => $a->id, 'amount' => 50_000]]]);
    expect($d->given()->has('lines'))->toBeTrue();

    expect(answer($d, ['payer' => ['id' => $b->id]])->given())->has('lines')->toBeFalse()->money('amount')->piasters->toBe(100_000);
});

it('asks which reservation when there are several, and never chooses', function () {
    $s = season();
    $c = customer();
    [$a, $b] = [reservation($s, $c), reservation($s, $c)];
    $d = draft(DraftType::CustomerPayment, ['payer' => ['id' => $c->id], ...paid(100_000)]);
    expect(asked($d))->toBe(['lines'])->and(asked(answer($d, ['lines' => [['reservation' => $b->id, 'amount' => null]]])))->toBe([])->and($a->id)->not->toBe($b->id);
});

it('forgets a split that the new amount no longer covers', function () {
    $r = reservation(season(), customer());
    $d = draft(DraftType::CustomerPayment, ['payer' => ['id' => $r->customer_id], ...paid(100_000), 'lines' => [['reservation' => $r->id, 'amount' => 80_000]]]);
    expect(answer($d, ['amount' => 90_000])->given()->has('lines'))->toBeTrue()->and(answer($d->fresh(), ['amount' => 70_000])->given()->has('lines'))->toBeFalse();
});

it('refuses the second of two changes made on the same version (A-39)', function () {
    season();
    $d = draft(DraftType::CustomerPayment);
    answer($d, ['amount' => 100]);

    expect(fn () => answer($d, ['amount' => 200]))->toThrow(StaleDraft::class)->and($d->fresh()->given()->money('amount')?->piasters)->toBe(100);
});

it('recognizes a customer by their number, and keeps the other name and a new second number apart (AC-15, AC-16)', function () {
    season();
    $c = customer();
    $payer = fn (mixed $value) => draft(DraftType::CustomerPayment, ['payer' => $value])->given()->customer('payer');

    expect($payer('+20 111 234 5678'))->id->toBe($c->id)->ask->toBeNull()->givenName->toBeNull()
        ->and($payer(['phones' => ['01112345678', '01012345678'], 'name' => 'محمود']))->id->toBe($c->id)->givenName->toBe('محمود')->extraPhones->toBe(['+201012345678'])
        ->and($payer(['phones' => ['01112345678'], 'name' => 'احمد محمد']))->givenName->toBeNull()
        ->and($payer(['phones' => ['01212345678', '01512345678'], 'name' => 'علي']))->ask->toBe('phones')
        ->and($payer(['phones' => ['01212345678', '01512345678'], 'name' => 'علي', 'both' => true]))->ask->toBeNull();

    customer('01012345678', 'محمود');
    expect($payer(['phones' => ['01112345678', '01012345678']]))->id->toBeNull()->ask->toBe('which');
});

it('works in the current season, and asks for one when it is closed (A-38)', function () {
    $s = season();
    $open = season(2028);
    $r = reservation($s, customer());
    app(SeasonService::class)->close(actor(), $s->fresh(), 'x');

    $d = draft(DraftType::CustomerPayment);
    expect($d->season_id)->toBeNull()->and(asked($d)[0])->toBe('season')
        ->and(fn () => answer($d, ['season' => $s->id]))->toThrow(InvalidAnswer::class)
        ->and(answer($d, ['season' => $open->id])->season_id)->toBe($open->id)
        ->and(fn () => draft(DraftType::ReservationCancel, ['reservation' => $r->id]))->toThrow(SeasonClosed::class)
        ->and(draft(DraftType::CustomerCreate)->season_id)->toBeNull();
});

it('takes the season of the record it is about', function () {
    season();
    $r = reservation($next = season(2028), customer());
    $d = draft(DraftType::ReservationShare, ['reservation' => $r->id]);
    expect($d->season_id)->toBe($next->id)->and(fn () => answer($d, ['season' => 1]))->toThrow(InvalidAnswer::class);
});

it('keeps a message whose kind nobody chose, and continues with the chosen kind', function () {
    season();
    $d = app(DraftService::class)->open(actor(), null, sourceText: 'مرحبا');
    expect($d)->type->toBeNull()->state->toBe(DraftState::Pending)->source_text->toBe('مرحبا')->and(asked($d))->toBe([]);

    $d = app(DraftService::class)->chooseType(actor(), $d, DraftType::CustomerPayment, $d->version);
    expect($d->type)->toBe(DraftType::CustomerPayment)->and($d->season_id)->not->toBeNull()->and(asked($d))->toContain('payer');
    $d = answer($d, ['amount' => 100]);
    $d = app(DraftService::class)->chooseType(actor(), $d, DraftType::OtherOutflow, $d->version);
    expect($d->given()->money('amount')?->piasters)->toBe(100)->and(asked($d))->toContain('category')->not->toContain('payer');
});

it('forgets an answer that is no longer possible when it is shown again', function () {
    season();
    [$a] = [account(), account('البنك')];
    $d = draft(DraftType::OtherOutflow, ['category' => 'other', ...paid(100), 'purpose' => 'نقل']);
    app(AccountService::class)->setActive(actor(), $a, false, $a->version);

    $d = app(DraftService::class)->refresh(actor(), $d);
    // Only one account is left, so it is filled in, and the user sees it on the card.
    expect($d->given()->id('account'))->toBe(account('البنك')->id)->and($d->given()->has('category'))->toBeTrue();
});

it('records who cancelled', function () {
    $d = draft(DraftType::CustomerCreate);
    $d = app(DraftService::class)->cancel($me = actor(), $d, $d->version);
    expect($d)->state->toBe(DraftState::Cancelled)->cancelled_by_user_id->toBe($me->user->id)->cancelled_at->not->toBeNull()
        ->and(AuditLog::where('action', 'draft.cancelled')->sole()->draft_id)->toBe($d->id);
});

it('discards only an open operation in the version that was shown', function () {
    $d = draft(DraftType::Transfer);
    $drafts = app(DraftService::class);
    expect(fn () => $drafts->discard(actor(), $d, 9))->toThrow(StaleDraft::class);
    $drafts->discard(actor(), $d, $d->version);
    expect(OperationDraft::count())->toBe(0);
    $d = $drafts->cancel(actor(), $other = draft(DraftType::Transfer), $other->version);
    expect(fn () => $drafts->discard(actor(), $d, $d->version))->toThrow(DraftNotOpen::class)->and(OperationDraft::count())->toBe(1);
});

it('adds words only while the kind is unknown', function () {
    $drafts = app(DraftService::class);
    $d = draft(null, text: 'أحمد 5000');
    expect($drafts->addText(actor(), $d, 'دفع', $d->version)->source_text)->toBe("أحمد 5000\nدفع")
        ->and(fn () => $drafts->addText(actor(), $t = draft(DraftType::Transfer), 'x', $t->version))->toThrow(InvalidAnswer::class);
});
