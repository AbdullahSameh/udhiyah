<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerResolutionService;
use App\Domain\Farms\FarmService;
use App\Domain\Finance\AccountService;
use App\Domain\Finance\AllocationLine;
use App\Domain\Finance\CustomerPaymentData;
use App\Domain\Finance\Exceptions\AccountHasEarlierTransactions;
use App\Domain\Finance\Exceptions\AccountInactive;
use App\Domain\Finance\Exceptions\AllocationExceedsPayment;
use App\Domain\Finance\Exceptions\InvalidAllocationTarget;
use App\Domain\Finance\Exceptions\InvalidTransactionDate;
use App\Domain\Finance\Exceptions\OperationKeyReused;
use App\Domain\Finance\Exceptions\PossibleDuplicate;
use App\Domain\Finance\Exceptions\TransferToSameAccount;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\Movement;
use App\Domain\Finance\OtherOutflowData;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Finance\PaymentService;
use App\Domain\Finance\TransactionType;
use App\Domain\Finance\TransferData;
use App\Domain\Reservations\Exceptions\ReservationNotActive;
use App\Domain\Reservations\ReservationService;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\BusinessDate;
use App\Domain\Shared\Exceptions\ReasonRequired;
use App\Domain\Shared\Exceptions\SeasonClosed;
use App\Domain\Shared\Exceptions\SeasonMismatch;
use App\Models\User;
use App\Support\Exceptions\InvalidValue;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/** A customer payment as someone would type it, without saying that it is a different one. */
function payAgain(Customer $payer, Season $s, string $egp = '5,000', ?string $on = null, PaymentMethod $method = PaymentMethod::Cash): FinancialTransaction
{
    $movement = new Movement(egp($egp), account(), $method, CarbonImmutable::parse($on ?? BusinessDate::today()->toDateString()));

    return app(PaymentService::class)->postCustomerPayment(actor(), new CustomerPaymentData($s, $payer, $movement), (string) Str::uuid());
}

it('records one payment that covers three reservations (AC-18)', function () {
    $s = season();
    [$a, $b, $c] = [reservation($s, customer()), reservation($s, customer('01012345678', 'محمود')), reservation($s, customer('01212345678', 'محمد'))];

    $tx = pay($a->customer, $s, '30,000', [[$a, '10,000'], [$b, '10,000'], [$c, '10,000']]);

    expect(FinancialTransaction::count())->toBe(1)->and($tx->reference)->toBe('TX-'.sprintf('%04d', $tx->id))
        ->and($tx->activeAllocations->sum(fn ($x) => $x->amount->piasters))->toBe(3_000_000)
        ->and(AuditLog::where('action', 'payment.posted')->count())->toBe(1);
});

it('accepts a deposit before any price exists (AC-01) and a farm payment before any weight (AC-19)', function () {
    $s = season();
    $r = reservation($s, customer());
    $o = farmOrder($s);
    $installment = app(FarmService::class)->addInstallment(actor(), $o, plannedAmount: egp('50,000'));

    expect(pay($r->customer, $s, '5000', [[$r, '5000']])->activeAllocations->sole()->reservation_id)->toBe($r->id)
        ->and(payFarm($o->farm, $s, '50,000', [[$o, '20,000'], [$installment, '30,000']])->activeAllocations)->toHaveCount(2);
});

it('posts once for a repeated key and refuses the key for other data (Review Focus 1)', function () {
    $s = season();
    $c = customer();
    $r = reservation($s, $c);
    $first = pay($c, $s, '5000', [[$r, '4000']], key: 'k1');

    expect(pay($c, $s, '5000', [[$r, '4000']], key: 'k1')->id)->toBe($first->id)
        ->and(fn () => pay($c, $s, '6000', [[$r, '4000']], key: 'k1'))->toThrow(OperationKeyReused::class)
        ->and(fn () => pay($c, $s, '5000', [[$r, '3000']], key: 'k1'))->toThrow(OperationKeyReused::class)
        ->and(fn () => pay($c, $s, '5000', key: 'k1'))->toThrow(OperationKeyReused::class)
        ->and(fn () => pay($c, $s, '5000', [[$r, '4000']], account('بنك'), 'k1'))->toThrow(OperationKeyReused::class)
        ->and(fn () => app(PaymentService::class)->postCustomerPayment(actor(), new CustomerPaymentData($s, $c, move('5000', on: '2026-12-01'), [new AllocationLine($r, egp('4000'))]), 'k1'))
        ->toThrow(OperationKeyReused::class)
        ->and(FinancialTransaction::count())->toBe(1);
});

it('asks before saving what looks like the same payment again (A-21)', function () {
    $s = season();
    $c = customer();
    $first = pay($c, $s, '5000');
    $again = fn (bool $accept, string $egp = '5000', ?string $on = null) => app(PaymentService::class)
        ->postCustomerPayment(actor(), new CustomerPaymentData($s, $c, move($egp, on: $on)), (string) Str::uuid(), $accept);

    expect(fn () => $again(false))->toThrow(fn (PossibleDuplicate $e) => expect($e->context()['references'])->toContain($first->reference))
        ->and($again(false, '5001')->id)->toBeGreaterThan($first->id)
        ->and($again(false, on: BusinessDate::today()->subDay()->toDateString())->id)->toBeGreaterThan($first->id) // an installment on another day
        ->and($again(true)->id)->toBeGreaterThan($first->id);
});

it('never questions equal installments on other days or weeks (AC-59)', function () {
    $s = season();
    $c = customer();
    foreach ([0, 1, 2, 7, 14] as $daysAgo) {
        payAgain($c, $s, on: BusinessDate::today()->subDays($daysAgo)->toDateString());
    }

    expect(balances()->customerCredit($c->id, $s->id)->piasters)->toBe(2_500_000);
});

it('asks only when customer, amount, method and date are all the same (AC-59)', function (Closure $different) {
    $s = season();
    $c = customer();
    payAgain($c, $s);

    expect($different($c, $s))->toBeInstanceOf(FinancialTransaction::class)
        ->and(fn () => payAgain($c, $s))->toThrow(PossibleDuplicate::class);
})->with([
    'another customer' => [fn ($c, $s) => payAgain(customer('01012345678'), $s)],
    'another amount' => [fn ($c, $s) => payAgain($c, $s, '5,001')],
    'another method' => [fn ($c, $s) => payAgain($c, $s, method: PaymentMethod::InstaPay)],
    'another date' => [fn ($c, $s) => payAgain($c, $s, on: BusinessDate::today()->subDay()->toDateString())],
]);

it('knows the customer by phone number and not by name (AC-60)', function () {
    $s = season();
    $c = customer('01112345678', 'أحمد محمد', '01012345678');
    payAgain($c, $s);
    $sender = fn (string $phone, string $name) => app(CustomerResolutionService::class)->resolve([$phone], $name);

    // The same name with another number is someone else.
    expect($sender('01212345678', 'أحمد محمد')->customer)->toBeNull()
        ->and(payAgain(customer('01212345678', 'أحمد محمد'), $s))->toBeInstanceOf(FinancialTransaction::class);

    // Their second number, written another way and with another name: the same customer. The name is only shown as a mismatch.
    $same = $sender('+20 101 234 5678', 'أبو كريم');
    expect($same->customer?->id)->toBe($c->id)->and($same->nameMismatch)->toBeTrue()
        ->and(fn () => payAgain($same->customer, $s))->toThrow(PossibleDuplicate::class)
        ->and($c->fresh()->name)->toBe('أحمد محمد');
});

it('asks also when the first payment was put in another season', function () {
    $c = customer();
    $first = payAgain($c, season(2027));

    expect(fn () => payAgain($c, season(2028)))->toThrow(fn (PossibleDuplicate $e) => expect($e->context()['references'])->toBe($first->reference));
});

it('compares expenses by category and farm payments by farm', function () {
    $s = season();
    $o = farmOrder($s);
    payFarm($o->farm, $s, '700');
    spend($s, OutflowCategory::Slaughtering, '700');
    $spend = fn (OutflowCategory $category) => app(PaymentService::class)
        ->postOtherOutflow(actor(), new OtherOutflowData($s, $category, move('700'), 'مصاريف'), (string) Str::uuid());

    expect(fn () => $spend(OutflowCategory::Slaughtering))->toThrow(PossibleDuplicate::class)
        ->and($spend(OutflowCategory::Other)->outflow_category)->toBe(OutflowCategory::Other);
});

it('rolls everything back when one allocation is wrong (AC-36)', function () {
    $s = season();
    $r = reservation($s, customer());

    expect(fn () => pay($r->customer, $s, '1000', [[$r, '600'], [$r, '600']]))->toThrow(AllocationExceedsPayment::class)
        ->and(FinancialTransaction::count())->toBe(0)->and(PaymentAllocation::count())->toBe(0);
});

it('refuses a date in the future or before the opening balance (A-17, A-18)', function (Closure $day) {
    $s = season();
    $c = customer();

    expect(fn () => app(PaymentService::class)->postCustomerPayment(actor(), new CustomerPaymentData($s, $c, move('100', on: $day())), 'k'))
        ->toThrow(InvalidTransactionDate::class)->and(FinancialTransaction::count())->toBe(0);
})->with([
    'tomorrow in Cairo' => [fn () => BusinessDate::today()->addDay()->toDateString()],
    'before the opening balance' => [fn () => '2025-12-31'],
]);

it('checks the opening date of both accounts of a transfer', function () {
    $new = app(AccountService::class)->setOpeningBalance(actor(), account('بنك'), egp('0'), BusinessDate::today(), 'حساب جديد', 1);

    expect(fn () => app(PaymentService::class)->postTransfer(actor(), new TransferData(season(), move('100', on: '2026-06-01'), $new), 'k'))
        ->toThrow(InvalidTransactionDate::class);
});

it('refuses an inactive account, a closed season and a deactivated user', function () {
    $s = season();
    $c = customer();
    $inactive = app(AccountService::class)->setActive(actor(), account('قديم'), false, 1);
    $post = fn (Movement $m, ?User $u = null) => fn () => app(PaymentService::class)->postCustomerPayment(actor($u), new CustomerPaymentData($s, $c, $m), (string) Str::uuid());

    expect($post(move('100', $inactive)))->toThrow(AccountInactive::class)
        ->and($post(move('100'), User::factory()->create(['is_active' => false])))->toThrow(AuthorizationException::class);

    app(SeasonService::class)->close(actor(), $s, 'انتهى');
    expect($post(move('100')))->toThrow(SeasonClosed::class)->and(FinancialTransaction::count())->toBe(0);
});

it('refuses new money on a cancelled reservation (A-24)', function () {
    $s = season();
    $r = reservation($s, customer());
    app(ReservationService::class)->cancel(actor(), $r, 'اعتذر');

    expect(fn () => pay($r->customer, $s, '1000', [[$r, '1000']]))->toThrow(ReservationNotActive::class);
});

it('refuses a reservation or order of another season', function () {
    [$s, $other] = [season(2027), season(2028)];
    $r = reservation($other, customer());
    $o = farmOrder($other);

    expect(fn () => pay($r->customer, $s, '1000', [[$r, '1000']]))->toThrow(SeasonMismatch::class)
        ->and(fn () => payFarm($o->farm, $s, '1000', [[$o, '1000']]))->toThrow(SeasonMismatch::class);
});

it('refuses another farm\'s order, and money on the wrong kind of record', function () {
    $s = season();
    $o = farmOrder($s);
    $r = reservation($s, customer());

    expect(fn () => payFarm(farm('مزرعة البركة'), $s, '1000', [[$o, '1000']]))->toThrow(InvalidAllocationTarget::class)
        ->and(fn () => pay($r->customer, $s, '1000', [[$o, '1000']]))->toThrow(InvalidAllocationTarget::class)
        ->and(fn () => payFarm($o->farm, $s, '1000', [[$r, '1000']]))->toThrow(InvalidAllocationTarget::class);
});

it('refuses a zero amount, a missing method and an expense without a reason', function () {
    $s = season();
    $c = customer();
    $noMethod = new Movement(egp('100'), account(), null, BusinessDate::today());

    expect(fn () => pay($c, $s, '0'))->toThrow(InvalidValue::class)
        ->and(fn () => pay($c, $s, '100', [[reservation($s, $c), '0']]))->toThrow(InvalidValue::class)
        ->and(fn () => app(PaymentService::class)->postCustomerPayment(actor(), new CustomerPaymentData($s, $c, $noMethod), 'k'))->toThrow(InvalidValue::class)
        ->and(fn () => app(PaymentService::class)->postOtherOutflow(actor(), new OtherOutflowData($s, OutflowCategory::Other, move('100'), ' '), 'k'))->toThrow(ReasonRequired::class);
});

it('stores a butcher payment and a transport expense with their categories (AC-45)', function () {
    $s = season();
    spend($s, OutflowCategory::Slaughtering, '4000');
    app(PaymentService::class)->postOtherOutflow(actor(), new OtherOutflowData($s, OutflowCategory::Other, move('600'), 'نقل الأبقار', 'سائق'), 'k');

    expect(FinancialTransaction::orderBy('id')->get()->map(fn ($t) => [$t->type, $t->outflow_category, $t->amount->piasters, $t->payee_text])->all())->toBe([
        [TransactionType::OtherOutflow, OutflowCategory::Slaughtering, 400_000, null],
        [TransactionType::OtherOutflow, OutflowCategory::Other, 60_000, 'سائق'],
    ]);
});

it('transfers between accounts without a method, but never to the same account', function () {
    $s = season();
    $svc = app(PaymentService::class);
    $movement = new Movement(egp('2000'), account(), null, BusinessDate::today(), ' REF-9 ');
    $tx = $svc->postTransfer(actor(), new TransferData($s, $movement, account('بنك')), 'k');

    expect($tx)->type->toBe(TransactionType::Transfer)->method->toBeNull()->to_account_id->toBe(account('بنك')->id)->external_ref->toBe('REF-9')
        ->and(fn () => $svc->postTransfer(actor(), new TransferData($s, $movement, account()), 'k2'))->toThrow(TransferToSameAccount::class);
});

it('refuses an opening balance date after an existing payment', function () {
    pay(customer(), season(), '100');
    $svc = app(AccountService::class);
    $tomorrow = BusinessDate::today()->addDay();

    expect(fn () => $svc->setOpeningBalance(actor(), account(), egp('0'), $tomorrow, 'خطأ', 1))->toThrow(AccountHasEarlierTransactions::class)
        ->and($svc->setOpeningBalance(actor(), account(), egp('0'), BusinessDate::today(), 'خطأ', 1)->version)->toBe(2);
});

it('keeps names and phones out of the audit entry', function () {
    $s = season();
    $r = reservation($s, customer());
    pay($r->customer, $s, '5000', [[$r, '5000']]);

    expect(AuditLog::where('action', 'payment.posted')->sole()->after)->toMatchArray([
        'amount' => 500_000, 'customer_id' => $r->customer_id, 'account_id' => account()->id, 'method' => PaymentMethod::Cash->value,
        'occurred_on' => CarbonImmutable::now('Africa/Cairo')->toDateString(),
        'allocations' => [['reservation_id' => $r->id, 'amount' => 500_000]],
    ]);
});
