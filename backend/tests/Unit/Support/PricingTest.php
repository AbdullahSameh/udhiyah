<?php

declare(strict_types=1);

use App\Support\Money;
use App\Support\Pricing;
use App\Support\ShareFraction;
use App\Support\WeightKg;

it('values a cow at whole EGP half-up (AC-02, D-05)', function (string $kg, string $price, int $egp) {
    expect(Pricing::cowValue(WeightKg::parse($kg), Money::parsePositive($price))->piasters)->toBe($egp * 100);
})->with([['450', '200', 90000], ['450', '197', 88650], ['450', '198', 89100], ['450', '197.25', 88763], ['450.5', '197.25', 88861], ['0.49', '1', 0], ['0.5', '1', 1]]);
it('charges a share at whole EGP half-up (AC-03, D-04)', function (string $kg, string $price, string $share, int $egp) {
    expect(Pricing::shareCharge(WeightKg::parse($kg), Money::parsePositive($price), ShareFraction::parse($share))->piasters)->toBe($egp * 100);
})->with([['450', '200', '1/4', 22500], ['450', '200', '1/7', 12857], ['450', '200', '3/7', 38571], ['450', '200', '1/1', 90000], ['1', '1', '1/2', 1]]);
it('splits the slaughtering fee by share at whole EGP half-up (D-15, D-16)', function (string $fee, string $share, int $egp) {
    expect(Pricing::feeShare(Money::parsePositive($fee), ShareFraction::parse($share))->piasters)->toBe($egp * 100);
})->with([['5000', '1/4', 1250], ['5000', '1/2', 2500], ['5000', '1/7', 714], ['5000', '3/7', 2143], ['5000', '1/1', 5000], ['5001', '1/2', 2501]]);
it('splits a zero fee into zero parts (D-25)', fn () => expect(Pricing::feeShare(Money::zero(), ShareFraction::parse('1/7'))->isZero())->toBeTrue());
it('values unbooked units that are not a valid share', function () {
    expect(Pricing::feeForUnits(Money::parsePositive('5000'), 90)->piasters)->toBe(107_100)
        ->and(Pricing::cowValueForUnits(WeightKg::parse('450'), Money::parsePositive('200'), 90)->piasters)->toBe(1_928_600)
        ->and(Pricing::feeForUnits(Money::parsePositive('5000'), 0)->piasters)->toBe(0)
        ->and(fn () => Pricing::feeForUnits(Money::parsePositive('5000'), 421))->toThrow(InvalidArgumentException::class);
});

it('stays exact at the largest weight and price', function () {
    expect(Pricing::cowValue(WeightKg::parse('2000'), Money::parsePositive('999999999.99'))->piasters)->toBe(199_999_999_998_000)
        ->and(Pricing::cowValue(WeightKg::parse('0.01'), Money::parsePositive('50'))->piasters)->toBe(100);
});

it('refuses negative prices and units', function () {
    expect(fn () => Pricing::feeForUnits(Money::fromPiasters(-100), 60))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Pricing::cowValueForUnits(WeightKg::parse('1'), Money::fromPiasters(-100), 60))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Pricing::feeForUnits(Money::fromPiasters(100), -1))->toThrow(InvalidArgumentException::class);
});
