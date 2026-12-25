<?php

declare(strict_types=1);

use App\Domain\Farms\FarmService;
use App\Domain\Finance\CorrectionService;
use App\Domain\Finance\OutflowCategory;
use App\Domain\Finance\RefundService;
use App\Domain\Reports\CashFlowFilter;
use App\Domain\Reports\CowTradeKind;

it('counts margin only for fully booked cows (AC-46)', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $c = customer();
    $a = cow(farmOrder($s, 5, '197', 'مزرعة الخير'), '450');
    $b = cow(farmOrder($s, 5, '198', 'مزرعة البركة'), '450');
    $third = cow($a->order, '450');
    $spare = cow($a->order, '450');
    seat($s, [reservation($s, $c, '1/1')], $a);
    seat($s, [reservation($s, $c, '1/2'), reservation($s, $c, '1/2')], $b);
    seat($s, [reservation($s, $c, '3/4')], $third);

    $result = reports()->seasonResult($s->fresh());

    expect($result->margin()->piasters)->toBe(225_000)
        ->and(array_map(fn ($m) => $m->piasters, $result->marginByFarm()))->toBe([$a->farm_id => 135_000, $b->farm_id => 90_000])
        ->and(array_map(fn ($t) => [$t->cow->id, $t->kind], $result->cows))->toBe([
            [$a->id, CowTradeKind::FullyBooked], [$b->id, CowTradeKind::FullyBooked], [$third->id, CowTradeKind::PartlyBooked], [$spare->id, CowTradeKind::NoGroup],
        ])
        ->and($result->cows[2])->margin->toBeNull()->purchase->amount->piasters->toBe(8_865_000)->booked->piasters->toBe(6_750_000)->unsold->piasters->toBe(2_250_000)
        ->and($result->cows[3])->margin->toBeNull()->purchase->amount->piasters->toBe(8_865_000)->booked->toBeNull()->unsold->toBeNull()
        ->and($result)->feesCharged->piasters->toBe(1_375_000)->unallocatedFee->piasters->toBe(125_000);
});

it('gives no margin while a weight or price is missing, and leaves removed cows out', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $o = farmOrder($s, 5);
    seat($s, [reservation($s, customer(), '1/1')], cow($o, '450'));                          // no farm price
    seat($s, [reservation($s, customer('01012345678'), '1/1')], cow($o));                    // no weight
    app(FarmService::class)->removeCow(actor(), cow($o, '450'), 'مريضة');

    $result = reports()->seasonResult($s->fresh());

    expect($result->cows)->toHaveCount(2)->and($result->cows[0])->margin->toBeNull()->selling->isFinalized()->toBeTrue()
        ->and($result->cows[1])->booked->toBeNull()
        ->and($result->margin()->isZero())->toBeTrue()->and($result->marginByFarm())->toBe([]);
});

it('compares fees charged with butcher costs, reversals included (AC-45)', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    seat($s, [reservation($s, customer(), '1/1')]);
    spend($s, OutflowCategory::Slaughtering, '4000');
    app(CorrectionService::class)->reverse(actor(), spend($s, OutflowCategory::Slaughtering, '500'), 'مكرر', 'k');
    spend($s, OutflowCategory::Other, '300');

    expect(reports()->seasonResult($s->fresh()))
        ->feesCharged->piasters->toBe(500_000)
        ->butcherPaid->piasters->toBe(400_000)
        ->slaughteringDifference()->piasters->toBe(100_000)
        ->otherOutflows->piasters->toBe(30_000);
});

it('reports rounding for seven sevenths (AC-42)', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    seat($s, array_map(fn (int $i) => reservation($s, customer("0101234567{$i}"), '1/7'), range(1, 7)));

    $result = reports()->seasonResult($s->fresh());

    expect($result)->cowRounding->piasters->toBe(100)->feeRounding->piasters->toBe(200)->feesCharged->piasters->toBe(499_800)
        ->and(reports()->customerBalances($s->fresh())->summary->total()->piasters)->toBe(7 * 1_357_100);
});

it('puts kept amounts on their own line (AC-51)', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $r = reservation($s, customer());
    pay($r->customer, $s, '10,000', [[$r, '10,000']]);
    $r = cancelReservation($r);
    app(RefundService::class)->setKeptAmount(actor(), $r, egp('1250'), 'مصاريف', $r->version);
    refund($r, '8750');

    expect(reports()->seasonResult($s->fresh()))->keptAmounts->piasters->toBe(125_000)->margin()->isZero()->toBeTrue()->feesCharged->isZero()->toBeTrue();
});

it('uses the corrected purchase cost and keeps overpaid money out of the margin (AC-53)', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $o = farmOrder($s, 1, '197');
    seat($s, [reservation($s, customer(), '1/1')], cow($o, '450'));
    payFarm($o->farm, $s, '88,650', [[$o, '88,650']]);
    $cashFlow = reports()->cashFlow(new CashFlowFilter($s));
    farmPrice($s, $o->farm, '195', 'اتفاق جديد');

    $result = reports()->seasonResult($s->fresh());

    expect($result->margin()->piasters)->toBe(225_000)
        ->and($result->otherOutflows->isZero())->toBeTrue()->and($result->cowRounding->isZero())->toBeTrue()
        ->and($result->farms->farms[0]->summary)->overpaid()->piasters->toBe(90_000)->remaining()->isZero()->toBeTrue()->paid()->piasters->toBe(8_865_000)
        ->and(reports()->cashFlow(new CashFlowFilter($s)))->toEqual($cashFlow);
});
