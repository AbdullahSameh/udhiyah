<?php

declare(strict_types=1);

use App\Domain\Customers\Customer;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Groups\GroupFill;
use App\Domain\Groups\GroupMember;
use App\Domain\Pricing\NotFinalizedReason;
use App\Domain\Reservations\ReservationService;
use App\Domain\Seasons\SeasonService;
use App\Support\Money;

it('runs a season from booking to final charges in any branch order', function () {
    $s = season();                                                     // no selling price, no slaughtering fee
    $g = group($s);                                                    // group before any farm order (BD-06)
    [$a, $b, $c] = [reservation($s, customer('01112345678', 'أحمد'), '1/2'),
        reservation($s, customer('01012345678', 'محمود'), '1/4', 'والد محمود'),
        reservation($s, customer('01212345678', 'محمد'), '1/4')];
    addMembers($g, [$a, $b, $c]);
    $oa = farmOrder($s, count: 2, farmName: 'مزرعة الخير');
    farmOrder($s, count: 1, priceEgp: '198', farmName: 'مزرعة البركة');
    $cow = cow($oa, '450');
    assignCow($g, $cow);
    expect(calc()->reservationCharge($b->fresh())->total()->reasons)->toBe([NotFinalizedReason::SellingPriceNotSet, NotFinalizedReason::SlaughterFeeNotSet]);
    app(SeasonService::class)->setSellingPrice(actor(), $s->fresh(), Money::parsePositive('200'), null, $s->fresh()->version);
    expect(calc()->reservationCharge($b->fresh())->total()->reasons)->toBe([NotFinalizedReason::SlaughterFeeNotSet]);
    app(SeasonService::class)->setSlaughterFee(actor(), $s->fresh(), Money::parsePositive('5000'), null, $s->fresh()->version);
    farmPrice($s->fresh(), farm('مزرعة الخير'), '197');                 // agreed after the order and the weight
    expect(array_map(fn ($r) => calc()->reservationCharge($r->fresh())->total()->amount->piasters, [$a, $b, $c]))->toBe([4_750_000, 2_375_000, 2_375_000]) // 95,000
        ->and(calc()->cowPurchaseValue($cow->fresh())->amount->piasters)->toBe(8_865_000);
    app(ReservationService::class)->cancel(actor(), $c->fresh(), 'اعتذر');
    addMembers($g->fresh(), [reservation($s, customer('01512345678', 'علي'), '1/4')]);
    expect(app(GroupAllocationService::class)->state($g->fresh())->fill)->toBe(GroupFill::Full)
        ->and(GroupMember::where('group_id', $g->id)->count())->toBe(4)
        ->and(Customer::count())->toBe(4)
        ->and(calc()->reservationCharge($a->fresh())->total()->amount->piasters)->toBe(4_750_000);
});
