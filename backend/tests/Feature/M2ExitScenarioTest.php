<?php

declare(strict_types=1);

use App\Domain\Finance\AccountService;
use App\Domain\Finance\AllocationService;
use App\Domain\Finance\CorrectionService;
use App\Domain\Finance\FarmPaymentData;
use App\Domain\Finance\FinanceCheck;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\ReceiptService;
use App\Domain\Finance\RefundService;
use App\Domain\Reports\CashFlowFilter;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\Exceptions\SeasonClosed;
use App\Support\Money;

it('runs a season to settlement and reports it exactly', function () {
    // The bookings of the M1 exit scenario: 1/2, 1/4 and 1/4 of a cow of 450 kg from an order of one cow.
    [$box, $bank] = [account('الخزنة', '1,000'), account('البنك', '500')];
    $s = season();
    [$a, $b, $c] = [
        reservation($s, customer('01112345678', 'أحمد'), '1/2'),
        reservation($s, customer('01012345678', 'محمود')),
        reservation($s, customer('01212345678', 'محمد')),
    ];
    $g = group($s);
    addMembers($g, [$a, $b, $c]);

    // Deposits before any price, one payment for three reservations.
    $deposit = pay($a->customer, $s, '30,000', [[$a, '15,000'], [$b, '5,000'], [$c, '10,000']]);
    expect(balances()->reservation($a)->remaining())->toBeNull();

    $o = farmOrder($s, 1, '197');
    assignCow($g, cow($o, '450'));
    $svc = app(SeasonService::class);
    $s = $svc->setSellingPrice(actor(), $s->fresh(), egp('200'), null, $s->fresh()->version);
    $s = $svc->setSlaughterFee(actor(), $s, egp('5,000'), null, $s->version);
    expect(balances()->reservation($a->fresh())->remaining()?->piasters)->toBe(3_250_000);

    // The third customer cancels, 1,250 is kept and the rest given back. Someone else takes the place.
    $c = cancelReservation($c);
    $c = app(RefundService::class)->setKeptAmount(actor(), $c, egp('1,250'), 'مصاريف', $c->version);
    $refund = refund($c, '8,750');
    $d = reservation($s, customer('01512345678', 'علي'));
    addMembers($g->fresh(), [$d]);
    pay($d->customer, $s, '23,750', [[$d, '23,750']]);

    // The farm is paid in full, then its price drops and it returns 900: the payment is corrected (D-38).
    payFarm($o->farm, $s, '50,000', [[$o, '50,000']]);
    $second = payFarm($o->farm, $s, '38,650', [[$o, '38,650']]);
    expect(balances()->farmOrder($o)->balance()?->isZero())->toBeTrue();
    farmPrice($s, $o->farm, '195', 'خطأ في السعر');
    expect(balances()->farmOrder($o->fresh())->overpaid()?->piasters)->toBe(90_000);
    app(CorrectionService::class)->correct(actor(), $second, new FarmPaymentData($s, $o->farm, move('37,750'), lines([[$o, '37,750']])), 'المزرعة ردت 900', 'returned');

    spend($s, OutflowCategory::Slaughtering, '4,000');
    spend($s, OutflowCategory::Other, '600');
    transfer($s, '10,000', $box, $bank);
    $last = pay($a->customer, $s, '32,500', [[$a, '32,500']]);
    pay($b->customer, $s, '18,750', [[$b, '18,750']]);

    $check = function () use ($s): void {
        $result = reports()->seasonResult($s->fresh());
        $customers = reports()->customerBalances($s->fresh())->summary;
        $farms = $result->farms;
        expect(array_map(fn (Money $m) => $m->piasters, [
            'customers remaining' => $customers->remaining(), 'customers overpaid' => $customers->overpaid(),
            'credit' => $customers->unallocatedCredit->plus($customers->creditOnCancelled()),
            'farms remaining' => $farms->remaining(), 'farms overpaid' => $farms->overpaid(), 'farms unallocated' => $farms->unallocated(),
            'margin' => $result->margin(), 'fees' => $result->feesCharged, 'butcher' => $result->butcherPaid,
            'difference' => $result->slaughteringDifference(), 'kept' => $result->keptAmounts, 'other' => $result->otherOutflows,
        ]))->toBe([
            'customers remaining' => 0, 'customers overpaid' => 0, 'credit' => 0,
            'farms remaining' => 0, 'farms overpaid' => 0, 'farms unallocated' => 0,
            'margin' => 225_000, 'fees' => 500_000, 'butcher' => 400_000, 'difference' => 100_000, 'kept' => 125_000, 'other' => 60_000,
        ])->and($customers->notFinalCount())->toBe(0)->and($result->reservationsNotFinal)->toBe(0);

        $net = reports()->cashFlow(new CashFlowFilter($s))->net();
        $accounts = balances()->accounts(FinancialAccount::pluck('id')->all());
        expect($net->piasters)->toBe(390_000)
            ->and(Money::sum($accounts)->piasters)->toBe(150_000 + $net->piasters)
            ->and(app(FinanceCheck::class)->problems())->toBe([]);
    };
    $check();

    $review = $svc->review($s->fresh());
    expect([$review->customersOwing, $review->reservationsNotFinal, $review->ordersNotFinal, $review->farmPricesMissing])->toBe([0, 0, 0, 0]);
    $svc->close(actor(), $s->fresh(), 'انتهى الموسم');

    $writes = [
        'payment' => fn () => pay($a->customer, $s, '1'),
        'farm payment' => fn () => payFarm($o->farm, $s, '1'),
        'expense' => fn () => spend($s, OutflowCategory::Other, '1'),
        'transfer' => fn () => transfer($s, '1', $box, $bank),
        'refund' => fn () => refund($a, '1'),
        'kept amount' => fn () => app(RefundService::class)->setKeptAmount(actor(), $c, egp('1'), 'x', $c->version),
        'reversal' => fn () => app(CorrectionService::class)->reverse(actor(), $last, 'x', 'k1'),
        'correction' => fn () => app(CorrectionService::class)->correct(actor(), $second->correctedBy()->sole(), new FarmPaymentData($s, $o->farm, move('1')), 'x', 'k2'),
        'void' => fn () => app(AllocationService::class)->void(actor(), $deposit->allocations()->first(), 'x'),
        'move' => fn () => app(AllocationService::class)->moveMoney(actor(), $a, $b, egp('1'), 'x'),
        'receipt' => fn () => app(ReceiptService::class)->attach(actor(), $refund, temporaryFile(jpeg())),
    ];
    $answers = array_map(function (Closure $write): string {
        try {
            $write();

            return 'saved';
        } catch (Throwable $e) {
            return $e::class;
        }
    }, $writes);
    expect($answers)->toBe(array_fill_keys(array_keys($writes), SeasonClosed::class));
    $check(); // closing changed nothing

    app(AccountService::class)->rename(actor(), $bank, 'بنك جديد', $bank->version); // accounts belong to no season
});
