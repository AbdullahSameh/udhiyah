<?php

declare(strict_types=1);

use App\Domain\Reservations\ReservationService;
use App\Domain\Seasons\SeasonService;
use App\Domain\Seasons\SeasonStatus;

function review($season)
{
    return app(SeasonService::class)->review($season->fresh());
}

it('lists what is still open before closing and closes anyway', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    [$a, $b] = [customer(), customer('01012345678', 'محمود علي')];
    [$owes, $paidMore, $cancelled] = [reservation($s, $a), reservation($s, $b), reservation($s, $b)];
    reservation($s, $a);                                                                    // no group yet: not final
    $khair = farmOrder($s, 1, '197');
    seat($s, [$owes, $paidMore], cow($khair, '450'));                                       // 23,750 each
    pay($a, $s, '10,500', [[$owes, '10,000']]);                                             // 500 on nothing
    pay($b, $s, '26,000', [[$paidMore, '25,000'], [$cancelled, '1,000']]);
    app(ReservationService::class)->cancel(actor(), $cancelled, 'اعتذر');
    payFarm($khair->farm, $s, '52,000', [[$khair, '50,000']]);                              // of 88,650, and 2,000 on nothing
    $baraka = farmOrder($s, 1, '198', 'مزرعة البركة');
    cow($baraka, '450');
    payFarm($baraka->farm, $s, '90,000', [[$baraka, '90,000']]);                            // of 89,100
    farmOrder($s, 1, null, 'مزرعة النور');                                                  // no price and no cow

    expect(review($s))
        ->reservationsNotFinal->toBe(1)
        ->customersOwing->toBe(1)
        ->customerRemaining->piasters->toBe(1_375_000)
        ->customerOverpaid->piasters->toBe(125_000)
        ->customerCredit->piasters->toBe(150_000)
        ->ordersNotFinal->toBe(1)
        ->farmRemaining->piasters->toBe(3_865_000)
        ->farmOverpaid->piasters->toBe(90_000)
        ->farmUnallocated->piasters->toBe(200_000)
        ->sellingPriceMissing->toBeFalse()
        ->slaughterFeeMissing->toBeFalse()
        ->farmPricesMissing->toBe(1);

    expect(app(SeasonService::class)->close(actor(), $s, 'انتهى')->status)->toBe(SeasonStatus::Closed);
});

it('names missing prices, and finds nothing else in an empty season', function () {
    expect(review(season()))
        ->sellingPriceMissing->toBeTrue()->slaughterFeeMissing->toBeTrue()->farmPricesMissing->toBe(0)
        ->reservationsNotFinal->toBe(0)->ordersNotFinal->toBe(0)->customersOwing->toBe(0)
        ->customerRemaining->isZero()->toBeTrue()->customerCredit->isZero()->toBeTrue()->farmRemaining->isZero()->toBeTrue();
});

it('counts a customer with two unpaid reservations once, and only this season', function () {
    $s = season(priceEgp: '200', feeEgp: '5000');
    $c = customer();
    seat($s, [reservation($s, $c), reservation($s, $c)]);
    $next = season(2028, '200', '5000');
    seat($next, [reservation($next, $c)]);

    expect(review($s))->customersOwing->toBe(1)->customerRemaining->piasters->toBe(4_750_000);
});

it('keeps an overpaid order visible after the season is closed (AC-53)', function () {
    $s = season();
    $o = farmOrder($s, 1, '197');
    cow($o, '450');
    payFarm($o->farm, $s, '88,650', [[$o, '88,650']]);
    farmPrice($s, $o->farm, '195', 'اتفاق جديد');
    app(SeasonService::class)->close(actor(), $s->fresh(), 'انتهى');

    expect(balances()->farmOrder($o->fresh())->overpaid()->piasters)->toBe(90_000)
        ->and(review($s)->farmOverpaid->piasters)->toBe(90_000);
});
