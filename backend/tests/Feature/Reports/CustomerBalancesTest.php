<?php

declare(strict_types=1);

use App\Domain\Finance\RefundService;
use Illuminate\Support\Facades\DB;

it('never shows an unpriced reservation as owing 0 (AC-34)', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    [$final, $loose, $paidOff] = [reservation($s, customer()), reservation($s, customer('01012345678')), reservation($s, customer('01212345678'))];
    seat($s, [$final, $paidOff]);
    pay($final->customer, $s, '10,000', [[$final, '10,000']]);
    pay($loose->customer, $s, '3,000', [[$loose, '3,000']]);
    pay($paidOff->customer, $s, '24,000', [[$paidOff, '23,750']]);

    $report = reports()->customerBalances($s->fresh());

    expect(array_map(fn ($b) => $b->reservation->id, $report->owing()))->toBe([$final->id])
        ->and($report->summary->notFinalCount())->toBe(1)
        ->and(array_map(fn ($m) => $m->piasters / 100, [
            $report->summary->cowShare(), $report->summary->slaughterFee(), $report->summary->total(), $report->summary->netPaid(), $report->summary->remaining(), $report->summary->unallocatedCredit,
        ]))->toBe([45000, 2500, 47500, 36750, 13750, 250])
        ->and($report->credits)->toHaveCount(1)->and($report->credits[0])->customer->id->toBe($paidOff->customer_id)->amount->piasters->toBe(25_000);
});

it('keeps a cancelled reservation in the report while it has money on it', function () {
    $s = season();
    $c = customer();
    [$refunded, $kept, $empty] = [reservation($s, $c), reservation($s, $c), reservation($s, $c)];
    pay($c, $s, '3,000', [[$refunded, '1,000'], [$kept, '2,000']]);
    foreach ([$refunded, $kept, $empty] as $r) {
        cancelReservation($r);
    }
    refund($refunded->fresh(), '1,000');
    app(RefundService::class)->setKeptAmount(actor(), $kept->fresh(), egp('500'), 'مصاريف', $kept->fresh()->version);

    $report = reports()->customerBalances($s->fresh());

    expect(array_map(fn ($b) => $b->reservation->id, $report->summary->reservations))->toBe([$kept->id])
        ->and($report->summary)->kept()->piasters->toBe(50_000)->creditOnCancelled()->piasters->toBe(150_000)->overpaid()->isZero()->toBeTrue()
        ->and($report->owing())->toBe([]);
});

it('narrows to one customer and one season', function () {
    [$s, $next] = [season(), season(2028)];
    [$a, $b] = [customer(), customer('01012345678')];
    foreach ([[$s, $a], [$s, $b], [$next, $a]] as [$in, $who]) {
        reservation($in, $who);
        pay($who, $in, '100');
    }

    expect(reports()->customerBalances($s, $a))
        ->summary->reservations->toHaveCount(1)->credits->toHaveCount(1)
        ->summary->unallocatedCredit->piasters->toBe(10_000);
});

it('runs a report on 100 reservations with a fixed number of queries', function (Closure $report) {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $fill = function (int $groups, int $from) use ($s): void {
        $o = farmOrder($s, $groups, farmName: "مزرعة {$from}");
        farmPrice($s, $o->farm, '197');
        for ($g = 0; $g < $groups; $g++) {
            $members = array_map(fn (int $i) => reservation($s, customer('010'.str_pad((string) ($from + $g * 5 + $i), 8, '0', STR_PAD_LEFT)), '1/7'), range(0, 4));
            seat($s, $members, cow($o, '450'));
            pay($members[0]->customer, $s, '100', [[$members[0], '50']]);
        }
    };
    $queries = function () use ($report, $s): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $report($s->fresh());

        return tap(count(DB::getQueryLog()), fn () => DB::disableQueryLog());
    };
    $fill(2, 1_000);
    $few = $queries();
    $fill(18, 2_000);

    expect($queries())->toBe($few);
})->with([
    'customers' => [fn ($s) => reports()->customerBalances($s)],
    'farms' => [fn ($s) => reports()->farmAccounts($s)],
    'season result' => [fn ($s) => reports()->seasonResult($s)],
    'overview' => [fn ($s) => reports()->overview($s)],
]);
