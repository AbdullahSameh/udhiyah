<?php

declare(strict_types=1);

use App\Domain\Finance\CorrectionService;
use App\Domain\Finance\CustomerPaymentData;
use App\Domain\Finance\Movement;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Finance\PaymentService;
use App\Domain\Reports\CashFlow;
use App\Domain\Reports\CashFlowFilter;
use Carbon\CarbonImmutable;

function flow(CashFlow $f): array
{
    return array_map(fn ($m) => $m->piasters / 100, [$f->customerPayments, $f->customerRefunds, $f->farmPayments, $f->slaughtering, $f->otherOutflows]);
}

it('nets payments, refunds and corrections and leaves transfers out (AC-34)', function () {
    $s = season();
    $r = reservation($s, customer());
    pay($r->customer, $s, '30,000', [[$r, '30,000']]);
    $wrong = pay($r->customer, $s, '5,000');
    app(CorrectionService::class)->correct(actor(), $wrong, new CustomerPaymentData($s, $r->customer, move('3,000')), 'رقم غلط', 'k');
    refund($r, '1,000');
    payFarm(farm(), $s, '50,000');
    transfer($s, '7,000', account(), account('البنك'));

    $flow = reports()->cashFlow(new CashFlowFilter($s));

    expect(flow($flow))->toBe([33000, 1000, 50000, 0, 0])
        ->and([$flow->inflow()->piasters, $flow->outflow()->piasters, $flow->net()->piasters])->toBe([3_300_000, 5_100_000, -1_800_000]);
});

it('takes the reversal of a refund and of an expense off their own lines', function () {
    $s = season();
    $r = reservation($s, customer());
    pay($r->customer, $s, '5,000', [[$r, '5,000']]);
    $svc = app(CorrectionService::class);
    $svc->reverse(actor(), refund($r, '1,000'), 'غلط', 'a');
    $svc->reverse(actor(), spend($s, OutflowCategory::Slaughtering, '700'), 'غلط', 'b');
    spend($s, OutflowCategory::Other, '200');

    expect(flow(reports()->cashFlow(new CashFlowFilter($s))))->toBe([5000, 0, 0, 0, 200]);
});

it('filters by season, date, account, method, customer and farm', function () {
    [$s, $next] = [season(), season(2028)];
    [$a, $b] = [customer(), customer('01012345678')];
    $bank = account('البنك');
    $post = fn ($season, $who, string $egp, $account, $method, string $on) => app(PaymentService::class)->postCustomerPayment(actor(),
        new CustomerPaymentData($season, $who, new Movement(egp($egp), $account, $method, CarbonImmutable::parse($on))), "{$egp}", true);
    $post($s, $a, '1', account(), PaymentMethod::Cash, '2026-02-01');
    $post($s, $a, '2', $bank, PaymentMethod::InstaPay, '2026-02-02');
    $post($s, $b, '4', account(), PaymentMethod::Cash, '2026-02-03');
    $post($next, $b, '8', $bank, PaymentMethod::BankTransfer, '2026-02-04');
    payFarm(farm(), $s, '16');
    payFarm(farm('مزرعة البركة'), $s, '32');

    $in = fn (...$filter) => reports()->cashFlow(new CashFlowFilter(...$filter))->customerPayments->piasters / 100;

    expect($in())->toBe(15)
        ->and($in(season: $s))->toBe(7)
        ->and($in(from: CarbonImmutable::parse('2026-02-02'), to: CarbonImmutable::parse('2026-02-03')))->toBe(6)
        ->and($in(account: $bank))->toBe(10)
        ->and($in(method: PaymentMethod::Cash))->toBe(5)
        ->and($in(customer: $b))->toBe(12)
        ->and($in(season: $s, customer: $b, method: PaymentMethod::InstaPay))->toBe(0)
        ->and(reports()->cashFlow(new CashFlowFilter(farm: farm()))->farmPayments->piasters)->toBe(1_600);
});
