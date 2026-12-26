<?php

declare(strict_types=1);

use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\RefundService;
use App\Domain\Reports\CashFlowFilter;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonService;
use App\Models\User;
use App\Presentation\Show;
use App\Support\Money;

beforeEach(fn () => fakeTelegram());

/** A final reservation, one that isn't, a farm that was paid too much, a kept amount and a butcher. */
function reportedSeason(): Season
{
    $s = currentSeason(priceEgp: '200', feeEgp: '5,000');
    $final = finalReservation($s);
    pay($final->customer, $s, '20,000', [[$final, '20,000']]);
    reservation($s, customer('01012345678', 'محمود'));
    $o = farmOrder($s, 1, '197', 'مزرعة النور');
    cow($o, '450');
    payFarm($o->farm, $s, '89,550', [[$o, '89,550']]);
    $gone = reservation($s, customer('01212345678', 'سعيد'));
    pay($gone->customer, $s, '3,000', [[$gone, '3,000']]);
    $gone = cancelReservation($gone);
    app(RefundService::class)->setKeptAmount(actor(), $gone, egp('1,250'), 'مصاريف', $gone->version);
    spend($s, OutflowCategory::Slaughtering, '4,000');
    transfer($s, '777', account(), account('البنك'));

    return $s;
}

function opensReport(User $u, string $name): string
{
    says($u, '/reports');
    taps($u, $name);

    return lastMessage($u);
}

/** @param list<Money> $amounts */
function expectAmounts(string $text, array $amounts): void
{
    app()->setLocale('ar');
    foreach ($amounts as $amount) {
        expect($text)->toContain(Show::money($amount));
    }
}

it('shows the same numbers as the panel pages', function () {
    $u = linkedUser();
    $s = reportedSeason();
    $overview = reports()->overview($s);
    expect(opensReport($u, 'ملخص الموسم'))->toContain((string) $overview->activeReservations, Show::cows($overview->bookedUnits), 'مزرعة النور');

    $balances = reports()->customerBalances($s);
    expectAmounts(opensReport($u, 'حسابات العملاء'), [$balances->summary->total(), $balances->summary->netPaid(), $balances->summary->remaining(), $balances->summary->creditOnCancelled(), $balances->summary->unallocatedCredit]);

    $farms = reports()->farmAccounts($s);
    expectAmounts(opensReport($u, 'حسابات المزارع'), [$farms->payable(), $farms->paid(), $farms->remaining(), $farms->overpaid(), $farms->unallocated()]);

    $result = reports()->seasonResult($s);
    expectAmounts(opensReport($u, 'نتيجة الموسم'), [$result->margin(), $result->feesCharged, $result->unallocatedFee, $result->butcherPaid, $result->slaughteringDifference(), $result->otherOutflows, $result->cowRounding, $result->feeRounding, $result->keptAmounts]);

    $flow = reports()->cashFlow(new CashFlowFilter($s));
    opensReport($u, 'التدفق النقدي');
    taps($u, 'الموسم كله');
    expectAmounts(lastMessage($u), [$flow->customerPayments, $flow->customerRefunds, $flow->farmPayments, $flow->slaughtering, $flow->otherOutflows, $flow->inflow(), $flow->outflow(), $flow->net()]);
});

it('lists only customers who owe, and counts the reservations without a final amount', function () {
    $u = linkedUser();
    reportedSeason();
    $text = opensReport($u, 'حسابات العملاء');
    expect(implode(lastButtons($u)))->toContain('أحمد محمد')->not->toContain('محمود', 'سعيد')->and($text)->toContain('مبلغها غير محدد وليست في الإجمالي: 1');
    taps($u, 'أحمد محمد');
    expect(lastMessage($u))->toContain('3,750');
});

it('leaves transfers out of the cash flow and never says "ربح" without "ليس"', function () {
    $u = linkedUser();
    reportedSeason();
    foreach (['ملخص الموسم', 'حسابات العملاء', 'حسابات المزارع', 'نتيجة الموسم', 'التدفق النقدي'] as $report) {
        expect(preg_replace('/ليس ربحًا/u', '', opensReport($u, $report)))->not->toContain('ربح', '777');
    }
    foreach (['اليوم', 'آخر 7 أيام', 'الموسم كله'] as $period) {
        taps($u, $period);
        expect(lastMessage($u))->toContain('ليس ربحًا')->not->toContain('777');
    }
});

it('reports a closed season', function () {
    $u = linkedUser();
    $s = reportedSeason();
    $new = season(2028);
    app(SeasonService::class)->setCurrent(actor(), $new);
    app(SeasonService::class)->close(actor(), $s->fresh(), 'انتهى');
    says($u, '/reports');
    expect(lastMessage($u))->toContain($new->name);
    taps($u, 'موسم آخر');
    taps($u, $s->name);
    taps($u, 'نتيجة الموسم');
    expect(lastMessage($u))->toContain($s->name, '4,000');
});

it('says when no amount is final yet', function () {
    $u = linkedUser();
    reservation(currentSeason(), customer());
    expect(opensReport($u, 'حسابات العملاء'))->toContain('غير محدد');
});
