<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Finance\AllocationLine;
use App\Domain\Finance\AllocationService;
use App\Domain\Finance\CorrectionService;
use App\Domain\Finance\CustomerPaymentData;
use App\Domain\Finance\Exceptions\AllocationsFixed;
use App\Domain\Finance\Exceptions\AlreadyReversed;
use App\Domain\Finance\Exceptions\CannotReverseReversal;
use App\Domain\Finance\Exceptions\CorrectionTypeMismatch;
use App\Domain\Finance\Exceptions\MoneyAlreadyUsed;
use App\Domain\Finance\Exceptions\NothingToCorrect;
use App\Domain\Finance\Exceptions\OperationKeyReused;
use App\Domain\Finance\FarmPaymentData;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\OtherOutflowData;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentService;
use App\Domain\Finance\RefundData;
use App\Domain\Finance\RefundService;
use App\Domain\Finance\TransactionType;
use App\Domain\Finance\TransferData;
use App\Domain\Reservations\ReservationService;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\Exceptions\ReasonRequired;
use App\Domain\Shared\Exceptions\SeasonClosed;
use App\Domain\Shared\Exceptions\SeasonMismatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function reverseTx(FinancialTransaction $tx, string $reason = 'خطأ', ?string $key = null): FinancialTransaction
{
    return app(CorrectionService::class)->reverse(actor(), $tx, $reason, $key ?? (string) Str::uuid());
}

it('corrects 5,000 to 3,000 and keeps the original (AC-23)', function () {
    $s = season();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '5000', [[$r, '5000']]);

    $new = app(CorrectionService::class)->correct(actor(), $tx, new CustomerPaymentData($s, $r->customer, move('3000'), lines([[$r, '3000']])), 'رقم غلط', 'k');

    expect($new->correction_of_tx_id)->toBe($tx->id)->and($tx->fresh())->amount->piasters->toBe(500_000)->isReversed()->toBeTrue()
        ->and(balances()->reservationNetPaid($r)->piasters)->toBe(300_000)->and(balances()->account(account())->piasters)->toBe(300_000)
        ->and(FinancialTransaction::count())->toBe(3)
        ->and($tx->fresh()->reversedBy->reason)->toBe('رقم غلط')
        ->and(AuditLog::where('action', 'transaction.corrected')->sole())->entity_id->toBe($tx->id)->reason->toBe('رقم غلط');
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE'); // the reversal mirrors its original
});

it('records cash a farm handed back as a correction (D-38, AC-58)', function () {
    $s = season();
    $o = farmOrder($s, 1, '195');
    cow($o, '450');
    $box = account(openingEgp: '100,000');
    $tx = payFarm($o->farm, $s, '88,650', [[$o, '88,650']]);

    app(CorrectionService::class)->correct(actor(), $tx, new FarmPaymentData($s, $o->farm, move('87,750'), lines([[$o, '87,750']])), 'المزرعة رجعت 900', 'k');

    expect(balances()->farmOrder($o->fresh()))->remaining()->piasters->toBe(0)->overpaid()->piasters->toBe(0)
        ->and(balances()->account($box)->piasters)->toBe(1_225_000);
});

it('corrects a payment under a kept amount when the result still covers it (Review Focus 3)', function () {
    $s = season();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '10,000', [[$r, '10,000']]);
    $r = app(ReservationService::class)->cancel(actor(), $r, 'اعتذر');
    $r = app(RefundService::class)->setKeptAmount(actor(), $r, egp('1250'), 'مصاريف', $r->version);
    $correct = fn (string $egp) => app(CorrectionService::class)
        ->correct(actor(), $tx, new CustomerPaymentData($s, $r->customer, move($egp), lines([[$r, $egp]])), 'رقم غلط', (string) Str::uuid());

    expect(fn () => $correct('1000'))->toThrow(MoneyAlreadyUsed::class)
        ->and(FinancialTransaction::count())->toBe(1)
        ->and($correct('9000')->amount->piasters)->toBe(900_000)
        ->and(balances()->reservationNetPaid($r)->piasters)->toBe(900_000);
});

it('refuses to reverse a payment that was refunded or kept', function () {
    $s = season();
    $c = customer();
    [$refunded, $kept] = [reservation($s, $c), reservation($s, $c)];
    $a = pay($c, $s, '1000', [[$refunded, '1000']]);
    refund($refunded, '100');
    $b = pay($c, $s, '2000', [[$kept, '2000']]);
    $kept = app(ReservationService::class)->cancel(actor(), $kept, 'اعتذر');
    app(RefundService::class)->setKeptAmount(actor(), $kept, egp('50'), 'مصاريف', $kept->version);
    $credit = pay($c, $s, '3000');
    app(RefundService::class)->refund(actor(), RefundData::forCredit($s, $c, move('1'), 'رد'), 'k');

    foreach ([$a, $b, $credit] as $tx) {
        expect(fn () => reverseTx($tx))->toThrow(MoneyAlreadyUsed::class);
    }
    expect(FinancialTransaction::where('type', 'reversal')->count())->toBe(0);
});

it('reverses a refund, an expense and a transfer', function () {
    $s = season();
    $r = reservation($s, customer());
    [$box, $bank] = [account(openingEgp: '1000'), account('بنك')];
    pay($r->customer, $s, '500', [[$r, '500']]);
    $refund = refund($r, '200');
    $expense = spend($s, OutflowCategory::Slaughtering, '300');
    $transfer = app(PaymentService::class)->postTransfer(actor(), new TransferData($s, move('400'), $bank), 'k');

    array_map(reverseTx(...), [$refund, $expense, $transfer]);

    expect([balances()->account($box)->piasters, balances()->account($bank)->piasters])->toBe([150_000, 0])
        ->and(balances()->reservationNetPaid($r)->piasters)->toBe(50_000)
        ->and($expense->fresh()->reversedBy->outflow_category)->toBe(OutflowCategory::Slaughtering);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
});

it('dates the reversal like the original (A-23) and copies only what is still allocated', function () {
    $s = season();
    [$a, $b] = [reservation($s, customer()), reservation($s, customer('01012345678'))];
    $tx = app(PaymentService::class)->postCustomerPayment(actor(), new CustomerPaymentData($s, $a->customer, move('1000', on: '2026-11-05'), lines([[$a, '600'], [$b, '400']])), 'k');
    app(AllocationService::class)->void(actor(), $tx->allocations->firstWhere('reservation_id', $b->id), 'نقل');

    $reversal = reverseTx($tx);

    expect($reversal)->type->toBe(TransactionType::Reversal)->occurred_on->toDateString()->toBe('2026-11-05')
        ->and($reversal->allocations)->toHaveCount(1)
        ->and(balances()->customerCredit($a->customer_id, $s->id)->piasters)->toBe(0)
        ->and(fn () => app(AllocationService::class)->allocate(actor(), $tx, new AllocationLine($a, egp('1'))))->toThrow(AllocationsFixed::class);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
});

it('moves a payment recorded for the wrong customer', function () {
    $s = season();
    [$wrong, $right] = [customer(), customer('01012345678', 'محمود')];
    $r = reservation($s, $right);
    $tx = pay($wrong, $s, '1000');

    app(CorrectionService::class)->correct(actor(), $tx, new CustomerPaymentData($s, $right, move('1000'), lines([[$r, '700']])), 'عميل آخر', 'k');

    expect(balances()->customerCredit($wrong->id, $s->id)->piasters)->toBe(0)
        ->and(balances()->customerCredit($right->id, $s->id)->piasters)->toBe(30_000)
        ->and(balances()->reservationNetPaid($r)->piasters)->toBe(70_000);
});

it('corrects a refund that was too small', function () {
    $s = season();
    $r = reservation($s, customer());
    pay($r->customer, $s, '1000', [[$r, '1000']]);
    $refund = refund($r, '100');
    $correct = fn (string $egp) => app(CorrectionService::class)->correct(actor(), $refund, RefundData::forReservation($r, move($egp), 'رد مبلغ'), 'رقم غلط', (string) Str::uuid());

    expect(fn () => $correct('1000.01'))->toThrow(MoneyAlreadyUsed::class)
        ->and($correct('1000')->refund_of_tx_id)->not->toBeNull()
        ->and(balances()->reservationNetPaid($r)->piasters)->toBe(0);
});

it('refuses what makes no sense', function () {
    $s = season();
    $c = customer();
    $tx = pay($c, $s, '1000');
    $reversal = reverseTx($tx);
    $other = pay($c, $s, '2000');
    $correct = fn (FinancialTransaction $tx, $data) => fn () => app(CorrectionService::class)->correct(actor(), $tx, $data, 'خطأ', (string) Str::uuid());
    $payment = new CustomerPaymentData($s, $c, move('5'));

    expect(fn () => reverseTx($tx))->toThrow(AlreadyReversed::class)
        ->and($correct($tx, $payment))->toThrow(AlreadyReversed::class)
        ->and(fn () => reverseTx($reversal))->toThrow(CannotReverseReversal::class)
        ->and($correct($reversal, $payment))->toThrow(CannotReverseReversal::class)
        ->and($correct($other, new OtherOutflowData($s, OutflowCategory::Other, move('5'), 'x')))->toThrow(CorrectionTypeMismatch::class)
        ->and($correct($other, new CustomerPaymentData(season(2028), $c, move('5'))))->toThrow(SeasonMismatch::class)
        ->and(fn () => reverseTx($other, ' '))->toThrow(ReasonRequired::class);

    app(SeasonService::class)->close(actor(), $s, 'انتهى');
    expect(fn () => reverseTx($other))->toThrow(SeasonClosed::class)->and($correct($other, $payment))->toThrow(SeasonClosed::class);
});

it('refuses a correction that changes nothing', function () {
    $s = season();
    $r = reservation($s, customer());
    $tx = pay($r->customer, $s, '3000', [[$r, '1000']]);
    $refund = refund($r, '100');
    $correct = fn (FinancialTransaction $tx, $data) => fn () => app(CorrectionService::class)->correct(actor(), $tx, $data, 'المبلغ 5000', (string) Str::uuid());

    expect($correct($tx, new CustomerPaymentData($s, $r->customer, move('3000'), lines([[$r, '1000']]))))->toThrow(NothingToCorrect::class)
        ->and($correct($refund, RefundData::forReservation($r, move('100'), $refund->reason)))->toThrow(NothingToCorrect::class)
        ->and(FinancialTransaction::count())->toBe(2);
    // The same money for something else is a correction.
    expect($correct($tx, new CustomerPaymentData($s, $r->customer, move('3000'), lines([[$r, '3000']])))()->correction_of_tx_id)->toBe($tx->id);
});

it('reverses or corrects once for a repeated key', function () {
    $s = season();
    $c = customer();
    [$a, $b] = [pay($c, $s, '1000'), pay($c, $s, '2000')];
    $first = reverseTx($a, key: 'k1');
    $correct = fn (string $egp) => app(CorrectionService::class)->correct(actor(), $b, new CustomerPaymentData($s, $c, move($egp)), 'خطأ', 'k2');
    $second = $correct('1500');

    expect(reverseTx($a, key: 'k1')->id)->toBe($first->id)
        ->and(fn () => reverseTx($b, key: 'k1'))->toThrow(OperationKeyReused::class)
        ->and($correct('1500')->id)->toBe($second->id)
        ->and(fn () => $correct('1600'))->toThrow(OperationKeyReused::class)
        ->and(FinancialTransaction::count())->toBe(5);
});
