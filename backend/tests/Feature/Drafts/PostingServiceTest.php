<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Customers\Customer;
use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\DraftWarning;
use App\Domain\Drafts\Exceptions\CustomerNowRegistered;
use App\Domain\Drafts\Exceptions\DraftIncomplete;
use App\Domain\Drafts\Exceptions\DraftNotOpen;
use App\Domain\Drafts\Exceptions\StaleDraft;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Operations\CustomerPaymentOperation;
use App\Domain\Drafts\OperationTools;
use App\Domain\Drafts\Posted;
use App\Domain\Finance\Exceptions\InvalidTransactionDate;
use App\Domain\Finance\Exceptions\PossibleDuplicate;
use App\Domain\Finance\Exceptions\ReceiptAlreadyUsed;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\ReceiptService;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\Exceptions\SeasonClosed;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

const NEW_PAYER = ['name' => 'أحمد محمد', 'phones' => ['+201112345678']];

function drafts(): DraftService
{
    return app(DraftService::class);
}

it('saves customer, phone and payment with one confirmation (AC-14, D-34)', function () {
    $s = season();
    $d = draft(DraftType::CustomerPayment, ['season' => $s->id, 'payer' => NEW_PAYER, ...paid(500_000), 'lines' => []]);
    expect($d->state)->toBe(DraftState::NeedsReview)->and(Customer::count())->toBe(0);

    $posted = post($d);

    $tx = FinancialTransaction::sole();
    expect($posted->state)->toBe(DraftState::Posted)->and($posted->result['records'][0]['reference'])->toBe($tx->reference)
        ->and($tx->source_draft_id)->toBe($d->id)->and($tx->idempotency_key)->toBe("draft:{$d->id}")
        ->and(balances()->customerCredit(Customer::sole()->id, $s->id)->piasters)->toBe(500_000)
        ->and(AuditLog::where('draft_id', $d->id)->pluck('action')->all())->toContain('customer.created', 'payment.posted', 'draft.posted');
});

it('posts once, whoever confirms twice (AC-20)', function () {
    season();
    $d = draft(DraftType::CustomerPayment, ['payer' => NEW_PAYER, ...paid(500_000)]);
    [$first, $second] = [post($d), post($d)];

    expect($second->result)->toEqual($first->result)->and($second->confirmed_by_user_id)->toBe($first->confirmed_by_user_id)->and(FinancialTransaction::count())->toBe(1);
});

it('leaves nothing behind when the payment is refused', function () {
    season();
    $d = draft(DraftType::CustomerPayment, ['payer' => NEW_PAYER, ...paid(500_000), 'date' => '2025-12-31']);

    expect(fn () => post($d))->toThrow(InvalidTransactionDate::class)
        ->and(Customer::count())->toBe(0)->and($d->fresh())->state->toBe(DraftState::NeedsReview)->version->toBe($d->version);
});

it('makes one customer from two cards with the same new number (Review Focus 3)', function () {
    season();
    $card = fn (string $name, int $amount) => draft(DraftType::CustomerPayment, ['payer' => [...NEW_PAYER, 'name' => $name], ...paid($amount)]);
    [$a, $same, $other] = [$card('أحمد محمد', 100), $card('احمد محمد', 200), $card('محمود', 300)];
    post($a);
    post($same);

    expect(Customer::count())->toBe(1)->and(FinancialTransaction::count())->toBe(2)
        ->and(fn () => post($other))->toThrow(CustomerNowRegistered::class)
        ->and(FinancialTransaction::count())->toBe(2);

    $other = drafts()->refresh(actor(), $other->fresh());
    expect($other->given()->customer('payer'))->id->toBe(Customer::sole()->id)->givenName->toBe('محمود');
    post($other);
    expect(FinancialTransaction::count())->toBe(3)->and(Customer::sole()->name)->toBe('أحمد محمد');
});

it('refuses a card that is older than the draft (AC-22)', function () {
    season();
    $d = draft(DraftType::CustomerPayment, ['payer' => NEW_PAYER, ...paid(500_000)]);
    drafts()->answer(actor(), $d, ['amount' => 600_000], $d->version);

    expect(fn () => post($d))->toThrow(StaleDraft::class)->and(FinancialTransaction::count())->toBe(0);
});

it('refuses an operation that misses something or was cancelled', function () {
    season();
    $d = draft(DraftType::CustomerPayment, ['payer' => NEW_PAYER]);
    expect(fn () => post($d))->toThrow(DraftIncomplete::class);
    $d = drafts()->cancel(actor(), $d, $d->version);
    expect(fn () => post($d))->toThrow(DraftNotOpen::class)->and(fn () => drafts()->answer(actor(), $d, ['amount' => 1], $d->version))->toThrow(DraftNotOpen::class);
});

it('asks about the duplicate and the receipt apart, and forgets both when the amount changes (AC-61)', function () {
    Storage::fake('receipts');
    $s = season();
    $c = customer();
    $first = pay($c, $s, '5,000');
    app(ReceiptService::class)->attach(actor(), $first, temporaryFile(jpeg()));
    $d = draft(DraftType::CustomerPayment, ['payer' => ['id' => $c->id], ...paid(500_000)]);
    $d = drafts()->addReceipt(actor(), $d, app(ReceiptService::class)->store(actor(), temporaryFile(jpeg())));

    expect(fn () => post($d))->toThrow(PossibleDuplicate::class);
    $d = drafts()->accept(actor(), $d, DraftWarning::PossibleDuplicate, $d->version);
    expect(fn () => post($d))->toThrow(ReceiptAlreadyUsed::class)->and(FinancialTransaction::count())->toBe(1);
    $d = drafts()->accept(actor(), $d, DraftWarning::ReceiptAlreadyUsed, $d->version);

    $d = drafts()->answer(actor(), $d, ['amount' => 500_000], $d->version);
    expect($d->accepted_warnings)->toBe([])->and(fn () => post($d))->toThrow(PossibleDuplicate::class);
    $d = drafts()->accept(actor(), $d, DraftWarning::PossibleDuplicate, $d->version);
    $d = drafts()->accept(actor(), $d, DraftWarning::ReceiptAlreadyUsed, $d->version);
    post($d);
    expect(FinancialTransaction::count())->toBe(2)->and(FinancialTransaction::orderByDesc('id')->first()->receipts()->count())->toBe(1);
});

it('keeps the draft when the season is closed meanwhile', function () {
    $s = season();
    $d = draft(DraftType::CustomerPayment, ['payer' => NEW_PAYER, ...paid(500_000)]);
    app(SeasonService::class)->close(actor(), $s, 'x');

    expect(fn () => post($d))->toThrow(SeasonClosed::class)->and($d->fresh()->state)->toBe(DraftState::NeedsReview);
});

it('puts at most what remains on the only reservation and keeps the rest as credit (A-36)', function () {
    $r = finalReservation(season(priceEgp: '200', feeEgp: '5,000'));
    pay($r->customer, $r->season, '21,750', [[$r, '21,750']]);
    post(draft(DraftType::CustomerPayment, ['payer' => ['id' => $r->customer_id], ...paid(500_000)]));

    expect(balances()->reservationNetPaid($r)->piasters)->toBe(2_375_000)->and(balances()->customerCredit($r->customer_id, $r->season_id)->piasters)->toBe(300_000);
});

it('keeps the whole payment as credit when the only reservation is paid in full (A-36)', function () {
    $r = finalReservation(season(priceEgp: '200', feeEgp: '5,000'));
    pay($r->customer, $r->season, '23,750', [[$r, '23,750']]);
    post(draft(DraftType::CustomerPayment, ['payer' => ['id' => $r->customer_id], ...paid(500_000)]));

    expect(balances()->reservationNetPaid($r)->piasters)->toBe(2_375_000)->and(balances()->customerCredit($r->customer_id, $r->season_id)->piasters)->toBe(500_000);
});

it('keeps it as credit when the user chooses so (A-36)', function () {
    $r = reservation(season(), customer());
    post(draft(DraftType::CustomerPayment, ['payer' => ['id' => $r->customer_id], ...paid(500_000), 'lines' => []]));

    expect(balances()->reservationNetPaid($r)->isZero())->toBeTrue()->and(balances()->customerCredit($r->customer_id, $r->season_id)->piasters)->toBe(500_000);
});

it('refuses a card whose split has changed meanwhile (A-36)', function () {
    $r = finalReservation(season(priceEgp: '200', feeEgp: '5,000'));
    $d = draft(DraftType::CustomerPayment, ['payer' => ['id' => $r->customer_id], ...paid(2_000_000)]);
    pay($r->customer, $r->season, '13,750', [[$r, '13,750']]);

    expect(fn () => post($d))->toThrow(StaleDraft::class)->and(FinancialTransaction::count())->toBe(1);

    post(drafts()->refresh(actor(), $d->fresh()));
    expect(balances()->reservationNetPaid($r)->piasters)->toBe(2_375_000)->and(balances()->customerCredit($r->customer_id, $r->season_id)->piasters)->toBe(1_000_000);
});

it('sees a reservation that a new customer got meanwhile (A-36)', function () {
    $s = season();
    $d = draft(DraftType::CustomerPayment, ['payer' => NEW_PAYER, ...paid(500_000)]);
    $r = reservation($s, customer());

    expect(fn () => post($d))->toThrow(StaleDraft::class);
    post(drafts()->refresh(actor(), $d->fresh()));
    expect(balances()->reservationNetPaid($r)->piasters)->toBe(500_000);
});

it('stays in its season when another one becomes current (A-38)', function () {
    $first = season();
    $d = draft(DraftType::CustomerPayment, ['payer' => NEW_PAYER, ...paid(500_000)]);
    app(SeasonService::class)->setCurrent(actor(), $second = season(2028));
    $d = drafts()->answer(actor(), $d, ['amount' => 600_000], $d->version);
    expect($d->season_id)->toBe($first->id)
        ->and(fn () => DB::transaction(fn () => DB::table('operation_drafts')->where('id', $d->id)->update(['season_id' => $second->id])))->toThrow(QueryException::class, 'UD041');

    post($d);
    expect(FinancialTransaction::sole()->season_id)->toBe($first->id);
});

it('names who created, changed and confirmed it (A-33)', function () {
    season();
    [$a, $b, $c] = [actor(), actor(), actor()];
    $d = draft(DraftType::CustomerPayment, ['payer' => NEW_PAYER, ...paid(500_000)], $a);
    expect($d)->created_by_user_id->toBe($a->user->id)->updated_by_user_id->toBe($a->user->id);
    $d = drafts()->answer($b, $d, ['amount' => 600_000], $d->version);

    expect(post($d, $c))->created_by_user_id->toBe($a->user->id)->updated_by_user_id->toBe($b->user->id)->confirmed_by_user_id->toBe($c->user->id)
        ->and(FinancialTransaction::sole()->posted_by_user_id)->toBe($c->user->id);
});

it('books and pays together, or neither', function () {
    season();
    $answers = ['customer' => NEW_PAYER, 'share' => 105, 'with_payment' => true, ...paid(500_000)];
    $d = draft(DraftType::Reservation, [...$answers, 'date' => '2025-12-31']);
    expect(fn () => post($d))->toThrow(InvalidTransactionDate::class)->and(Reservation::count())->toBe(0)->and(Customer::count())->toBe(0);

    $posted = post(draft(DraftType::Reservation, $answers));
    expect(array_column($posted->result['records'], 'type'))->toBe(['reservation', 'transaction'])
        ->and(balances()->reservationNetPaid(Reservation::sole())->piasters)->toBe(500_000);
});

it('reports the error of a deferred check as a refusal', function () {
    $s = season();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '100', [[$r, '100']]);
    $d = draft(DraftType::CustomerPayment, ['payer' => ['id' => $r->customer_id], ...paid(500_000)]);
    // A reversal without the allocations of the original: only a deferred trigger notices.
    app()->bind(CustomerPaymentOperation::class, fn () => new class(app(OperationTools::class), $tx) extends CustomerPaymentOperation
    {
        public function __construct(OperationTools $tools, private FinancialTransaction $original)
        {
            parent::__construct($tools);
        }

        public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
        {
            $row = $this->original->only(['season_id', 'account_id', 'customer_id']);
            $id = DB::table('financial_transactions')->insertGetId([...$row, 'type' => 'reversal', 'direction' => 'out', 'amount' => 10_000, 'method' => 'cash',
                'occurred_on' => $this->original->occurred_on->toDateString(), 'reason' => 'x', 'reverses_tx_id' => $this->original->id, 'idempotency_key' => 'bad', 'posted_by_user_id' => $actor->user->id]);

            return new Posted([FinancialTransaction::findOrFail($id)]);
        }
    });

    expect(fn () => post($d))->toThrow(Exception::class)->and($d->fresh()->state)->toBe(DraftState::NeedsReview)->and(FinancialTransaction::count())->toBe(1);
});
