<?php

declare(strict_types=1);

use App\Domain\Farms\FarmService;
use App\Domain\Pricing\AllocationSplit;
use App\Domain\Pricing\NotFinalizedReason;
use App\Domain\Reservations\ReservationService;
use App\Support\WeightKg;

it('is not finalized — never zero — while anything is missing (AC-01)', function () {
    $s = season();
    $r = reservation($s, customer());
    $reasons = fn () => calc()->reservationCharge($r->fresh())->total()->reasons;
    expect(calc()->reservationCharge($r)->total())->isFinalized()->toBeFalse()->amount->toBeNull()
        ->and($reasons())->toBe([NotFinalizedReason::NotInGroup, NotFinalizedReason::SellingPriceNotSet, NotFinalizedReason::SlaughterFeeNotSet]);
    $g = group($s);
    addMembers($g, [$r]);
    expect($reasons())->toBe([NotFinalizedReason::GroupHasNoCow, NotFinalizedReason::SellingPriceNotSet, NotFinalizedReason::SlaughterFeeNotSet]);
    assignCow($g, cow(farmOrder($s)));
    expect($reasons())->toBe([NotFinalizedReason::CowNotWeighed, NotFinalizedReason::SellingPriceNotSet, NotFinalizedReason::SlaughterFeeNotSet]);
});
it('shows the cow share but no total while the slaughtering fee is not set (AC-40, D-19)', function () {
    $s = season(priceEgp: '200');
    $r = reservation($s, customer());
    $g = group($s);
    addMembers($g, [$r]);
    assignCow($g, cow(farmOrder($s), '450'));
    $charge = calc()->reservationCharge($r->fresh());
    expect($charge->cowShare->amount->piasters)->toBe(2_250_000)
        ->and($charge->slaughterFee->reasons)->toBe([NotFinalizedReason::SlaughterFeeNotSet])
        ->and($charge->total())->amount->toBeNull()->reasons->toBe([NotFinalizedReason::SlaughterFeeNotSet]);
});
it('treats a zero fee as known and free (AC-48, D-25)', function () {
    $s = season(priceEgp: '200', feeEgp: '0');
    $r = reservation($s, customer());
    $g = group($s);
    addMembers($g, [$r]);
    assignCow($g, cow(farmOrder($s), '450'));
    $charge = calc()->reservationCharge($r->fresh());
    expect($charge->slaughterFee)->isFinalized()->toBeTrue()->amount->piasters->toBe(0)->and($charge->total()->amount->piasters)->toBe(2_250_000);
});
it('values cows by season selling price and farm season price (AC-02)', function () {
    $s = season(priceEgp: '200');
    $a = cow(farmOrder($s, priceEgp: '197', farmName: 'مزرعة الخير'), '450');
    $b = cow(farmOrder($s, priceEgp: '198', farmName: 'مزرعة البركة'), '450');
    expect(calc()->cowSellingValue($a)->amount->piasters)->toBe(9_000_000)->and(calc()->cowSellingValue($b)->amount->piasters)->toBe(9_000_000)
        ->and(calc()->cowPurchaseValue($a)->amount->piasters)->toBe(8_865_000)->and(calc()->cowPurchaseValue($b)->amount->piasters)->toBe(8_910_000);
});
it('charges a quarter 22,500 + 1,250 = 23,750 whatever the farm (AC-03, AC-39)', function (string $farm, string $farmPrice) {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $c = customer();
    $g = group($s);
    $rs = array_map(fn ($i) => reservation($s, $c, '1/4', "م$i"), range(1, 4));
    addMembers($g, $rs);
    assignCow($g, cow(farmOrder($s, priceEgp: $farmPrice, farmName: $farm), '450'));
    $charges = array_map(fn ($r) => calc()->reservationCharge($r->fresh()), $rs);
    expect($charges[0]->cowShare->amount->piasters)->toBe(2_250_000)->and($charges[0]->slaughterFee->amount->piasters)->toBe(125_000)
        ->and(array_map(fn ($c) => $c->total()->amount->piasters, $charges))->toBe([2_375_000, 2_375_000, 2_375_000, 2_375_000]); // 95,000 per cow
})->with([['مزرعة الخير', '197'], ['مزرعة البركة', '198']]);

$split = fn (AllocationSplit $x) => [$x->total->piasters, $x->charged->piasters, $x->open->piasters, $x->rounding->piasters];
it('splits the fee by share and never moves an empty quarter onto the others (AC-41, D-15)', function () use ($split) {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $g = group($s);
    [$a, $b, $c] = [reservation($s, customer('01112345678'), '1/2'), reservation($s, customer('01012345678'), '1/4'), reservation($s, customer('01212345678'), '1/4')];
    addMembers($g, [$a, $b, $c]);
    assignCow($g, cow(farmOrder($s), '450'));
    $fees = fn () => array_map(fn ($r) => calc()->reservationCharge($r->fresh())->slaughterFee->amount->piasters, [$a, $b]);
    expect($fees())->toBe([250_000, 125_000])->and($split(calc()->groupSplit($g->fresh())->fee))->toBe([500_000, 500_000, 0, 0]);
    app(ReservationService::class)->cancel(actor(), $c, 'اعتذر');
    expect($fees())->toBe([250_000, 125_000])
        ->and($split(calc()->groupSplit($g->fresh())->fee))->toBe([500_000, 375_000, 125_000, 0])
        ->and($split(calc()->groupSplit($g->fresh())->cow))->toBe([9_000_000, 6_750_000, 2_250_000, 0])
        ->and(calc()->reservationCharge($c->fresh())->total()->amount->piasters)->toBe(0);           // cancelled after weighing and pricing (AC-50)
});
it('rounds sevenths per part and reports both differences (AC-42, D-04, D-16)', function () use ($split) {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $g = group($s);
    $c = customer();
    $rs = array_map(fn ($i) => reservation($s, $c, '1/7', "م$i"), range(1, 7));
    addMembers($g, $rs);
    assignCow($g, cow(farmOrder($s), '450'));
    foreach ($rs as $r) {
        expect(calc()->reservationCharge($r->fresh())->total()->amount->piasters)->toBe(1_357_100);
    } // 12,857 + 714
    expect($split(calc()->groupSplit($g->fresh())->cow))->toBe([9_000_000, 8_999_900, 0, 100])
        ->and($split(calc()->groupSplit($g->fresh())->fee))->toBe([500_000, 499_800, 0, 200]);
});
it('charges a cancelled reservation nothing (A-12)', function () {
    $r = app(ReservationService::class)->cancel(actor(), reservation(season(priceEgp: '200', feeEgp: '5000'), customer()), 'x');
    expect(calc()->reservationCharge($r)->total())->isFinalized()->toBeTrue()->amount->piasters->toBe(0);
});
it('finalizes a farm payable only with the farm season price, all cows and all weights (D-05, D-17)', function () {
    $s = season();
    $o = farmOrder($s, count: 2);
    cow($o, '450');
    expect(calc()->farmOrderPayable($o)->reasons)->toBe([NotFinalizedReason::CowsMissing, NotFinalizedReason::PurchasePriceNotSet]);
    farmPrice($s, farm(), '197.25');
    $second = cow($o);
    expect(calc()->farmOrderPayable($o->fresh())->reasons)->toBe([NotFinalizedReason::CowNotWeighed]);
    app(FarmService::class)->recordWeight(actor(), $second, WeightKg::parse('450.5'), null, $second->version);
    expect(calc()->farmOrderPayable($o->fresh())->amount->piasters)->toBe(17_762_400); // 88,763 + 88,861
});

it('drops a removed cow from the payable and owes nothing for a called-off order (D-24, D-28, AC-52)', function () {
    $s = season();
    $farms = app(FarmService::class);
    $o = farmOrder($s, count: 2, priceEgp: '197');
    cow($o, '450');
    $b = cow($o, '460');
    $farms->removeCow(actor(), $b, 'نفقت');
    expect(calc()->farmOrderPayable($o->fresh())->reasons)->toBe([NotFinalizedReason::CowsMissing]);
    $farms->amendCount(actor(), $o->fresh(), 1, 'بقرة واحدة بس');
    expect(calc()->farmOrderPayable($o->fresh())->amount->piasters)->toBe(8_865_000);
    $off = farmOrder($s, count: 3, farmName: 'مزرعة البركة');                                        // no agreed price
    expect(calc()->farmOrderPayable($farms->amendCount(actor(), $off, 0, 'اتلغى'))->amount->piasters)->toBe(0);
});
