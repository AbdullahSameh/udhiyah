<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Farms\FarmService;
use App\Domain\Pricing\NotFinalizedReason;
use App\Domain\Reservations\ReservationService;
use App\Domain\Seasons\SeasonService;
use App\Support\Money;
use App\Support\WeightKg;
use Illuminate\Support\Facades\DB;

function quarterOfWeighedCow(): array // 1/4 of a 450 kg cow, price 200, fee 5,000
{
    $s = season(priceEgp: '200', feeEgp: '5000');
    $r = reservation($s, customer());
    $g = group($s);
    $c = cow(farmOrder($s, priceEgp: '197'), '450');
    addMembers($g, [$r]);
    assignCow($g, $c);

    return [$s->fresh(), $r, $c->fresh()];
}
it('previews and records a customer price correction', function (string $preview, string $setter, string $newEgp, int $afterTotal) {
    [$s] = quarterOfWeighedCow();
    $impact = app(SeasonService::class)->{$preview}($s, Money::parsePositive($newEgp));
    expect($impact->affectedCount())->toBe(1)->and($impact->rows[0]->before->total()->amount->piasters)->toBe(2_375_000)
        ->and($impact->rows[0]->after->total()->amount->piasters)->toBe($afterTotal);
    app(SeasonService::class)->{$setter}(actor(), $s, Money::parsePositive($newEgp), 'تصحيح', $s->version);
    expect(json_decode(DB::table('season_price_changes')->latest('id')->value('impact'), true)['affected'])->toBe(1);
})->with([
    'selling price 220' => ['previewSellingPriceChange', 'setSellingPrice', '220', 2_600_000],  // 24,750 + 1,250
    'slaughtering fee 6,000' => ['previewSlaughterFeeChange', 'setSlaughterFee', '6000', 2_400_000], // 22,500 + 1,500
]);
it('previews a weight change for member charges and purchase value', function () {
    [, , $c] = quarterOfWeighedCow();
    $impact = app(FarmService::class)->previewWeightChange($c, WeightKg::parse('460'));
    expect($impact->rows[0]->after->total()->amount->piasters)->toBe(2_425_000)                 // 23,000 + 1,250: the fee ignores weight
        ->and($impact->purchaseBefore->amount->piasters)->toBe(8_865_000)->and($impact->purchaseAfter->amount->piasters)->toBe(9_062_000);
});
it('previews a farm price correction across all of that farm\'s orders in the season only', function () {
    [$s, $r] = quarterOfWeighedCow();
    $khair = farm('مزرعة الخير');                              // order 1: agreed 10, one cow weighed
    $full = farmOrder($s, count: 1);
    cow($full, '450');                                          // order 2, same farm: complete
    cow(farmOrder($s, count: 1, priceEgp: '198', farmName: 'مزرعة البركة'), '450');
    farmOrder(season(2028), count: 1, priceEgp: '205');
    $impact = app(FarmService::class)->previewSeasonPurchasePriceChange($s, $khair, Money::parsePositive('196'));
    expect($impact->rows)->toHaveCount(2)->and($impact->affectedCount())->toBe(2)
        ->and($impact->rows[0]->payableAfter->isFinalized())->toBeFalse()
        ->and([$impact->rows[0]->weighedBefore->piasters, $impact->rows[0]->weighedAfter->piasters])->toBe([8_865_000, 8_820_000])
        ->and([$impact->rows[1]->payableBefore->amount->piasters, $impact->rows[1]->payableAfter->amount->piasters])->toBe([8_865_000, 8_820_000]);
    farmPrice($s, $khair, '196', 'خطأ إدخال');
    expect(calc()->farmOrderPayable($full->fresh())->amount->piasters)->toBe(8_820_000)
        ->and(calc()->reservationCharge($r->fresh())->total()->amount->piasters)->toBe(2_375_000)
        ->and(json_decode(DB::table('farm_season_price_changes')->latest('id')->value('impact'), true)['affected'])->toBe(2);
});
it('previews clearing a value and setting it for the first time', function () {
    [$s, $r, $c] = quarterOfWeighedCow();
    $cleared = app(SeasonService::class)->previewSlaughterFeeChange($s, null);
    expect($cleared->affectedCount())->toBe(1)->and($cleared->rows[0]->after->total()->reasons)->toBe([NotFinalizedReason::SlaughterFeeNotSet])
        ->and($cleared->rows[0]->after->cowShare->amount->piasters)->toBe(2_250_000)
        ->and(app(FarmService::class)->previewWeightChange($c, null)->rows[0]->after->total()->reasons)->toBe([NotFinalizedReason::CowNotWeighed])
        ->and(app(FarmService::class)->previewSeasonPurchasePriceChange($s, farm(), null)->rows[0]->weighedAfter)->toBeNull();
    $loose = reservation($s, customer('01012345678'));                     // no group yet: only its fee part is known
    $fee = app(SeasonService::class)->previewSlaughterFeeChange($s, Money::parsePositive('6000'));
    expect($fee->affectedCount())->toBe(2)->and($fee->rows[1]->reservationId)->toBe($loose->id)
        ->and(app(SeasonService::class)->previewSellingPriceChange($s, Money::parsePositive('220'))->affectedCount())->toBe(1);
});
it('leaves cancelled reservations and other seasons out, and changes nothing by looking', function () {
    [$s, $r] = quarterOfWeighedCow();
    $gone = reservation($s, customer('01012345678'));
    app(ReservationService::class)->cancel(actor(), $gone, 'اعتذر');
    reservation(season(2028, '200', '5000'), customer('01212345678'));
    $impact = app(SeasonService::class)->previewSellingPriceChange($s, Money::parsePositive('220'));
    expect(array_map(fn ($row) => $row->reservationId, $impact->rows))->toBe([$r->id])
        ->and($s->fresh()->selling_price_per_kg->piasters)->toBe(20000)->and($s->fresh()->version)->toBe($s->version);
});
it('records the impact of a weight correction in the audit log', function () {
    [, , $c] = quarterOfWeighedCow();
    app(FarmService::class)->recordWeight(actor(), $c, WeightKg::parse('460'), 'إعادة وزن', $c->version);
    expect(AuditLog::where('action', 'cow.weight_recorded')->latest('id')->first()->after)->weight_kg->toBe('460.00')->impact->affected->toBe(1);
});
it('counts a reservation as affected only when an amount changes', function () {
    $s = season();
    reservation($s, customer());                                          // no group: a selling price changes no amount yet
    expect(app(SeasonService::class)->previewSellingPriceChange($s, Money::parsePositive('200'))->affectedCount())->toBe(0);
});

it('previews the remaining amount for every changed reservation (AC-44)', function () {
    [$s, $r] = quarterOfWeighedCow();
    $other = reservation($s, customer('01012345678'));
    pay($r->customer, $s, '10,000', [[$r, '10,000']]);

    $rows = app(SeasonService::class)->previewSlaughterFeeChange($s, egp('6000'))->affected();

    expect([$rows[0]->balanceBefore()->piasters, $rows[0]->balanceAfter()->piasters])->toBe([1_375_000, 1_400_000])
        ->and($rows[1])->reservationId->toBe($other->id)->balanceBefore()->toBeNull()->balanceAfter()->toBeNull();

    app(SeasonService::class)->setSlaughterFee(actor(), $s, egp('6000'), 'الجزار زود', $s->version);
    expect(json_decode(DB::table('season_price_changes')->latest('id')->value('impact'), true)['rows'][0])
        ->toMatchArray(['net_paid' => 1_000_000, 'balance_before' => 1_375_000, 'balance_after' => 1_400_000]);
});

it('previews an overpaid order before the farm price is corrected (AC-53)', function () {
    $s = season();
    $o = farmOrder($s, 1, '197');
    cow($o, '450');
    payFarm($o->farm, $s, '88,650', [[$o, '88,650']]);

    $row = app(FarmService::class)->previewSeasonPurchasePriceChange($s, $o->farm, egp('195'))->affected()[0];

    expect([$row->balanceBefore()->piasters, $row->balanceAfter()->piasters])->toBe([0, -90_000])
        ->and($row->toArray())->toMatchArray(['paid' => 8_865_000, 'balance_before' => 0, 'balance_after' => -90_000]);
});

it('previews a smaller debt while the last installment is unpaid (AC-47)', function () {
    $s = season();
    $o = farmOrder($s, 1, '197');
    cow($o, '450');
    $installment = app(FarmService::class)->addInstallment(actor(), $o, null, egp('50,000'));
    payFarm($o->farm, $s, '50,000', [[$installment, '50,000']]);

    $row = app(FarmService::class)->previewSeasonPurchasePriceChange($s, $o->farm, egp('195'))->affected()[0];

    expect([$row->balanceBefore()->piasters, $row->balanceAfter()->piasters])->toBe([3_865_000, 3_775_000]);
});

it('previews what a new weight does to the farm order', function () {
    $s = season();
    $o = farmOrder($s, 1, '197');
    $c = cow($o, '450');
    payFarm($o->farm, $s, '88,650', [[$o, '88,650']]);

    $impact = app(FarmService::class)->previewWeightChange($c, WeightKg::parse('460'));

    expect($impact->order)->farmOrderId->toBe($o->id)->isAffected()->toBeTrue()
        ->and([$impact->order->balanceBefore()->piasters, $impact->order->balanceAfter()->piasters])->toBe([0, 197_000])
        ->and($impact->toArray()['order'])->toMatchArray(['balance_after' => 197_000])
        ->and(app(FarmService::class)->previewWeightChange($c, null)->order->balanceAfter())->toBeNull();
});

it('reads what was paid once for a whole preview', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    seat($s, array_map(fn (int $i) => reservation($s, customer("0101234567{$i}")), [1, 2, 3, 4]));

    DB::enableQueryLog();
    app(SeasonService::class)->previewSlaughterFeeChange($s, egp('6000'));

    expect(collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'payment_allocations')))->toHaveCount(1);
});
