<?php

declare(strict_types=1);

use App\Domain\Farms\FarmSeasonPrice;
use App\Domain\Farms\FarmService;
use App\Domain\Shared\Exceptions\ConcurrentModification;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Support\Money;

it('lets only one of two simultaneous first prices win', function () {
    $s = season();
    $f = farm();
    $b = secondConnection();
    $b->beginTransaction();
    $b->table('farm_season_prices')->insert(['season_id' => $s->id, 'farm_id' => $f->id, 'purchase_price_per_kg' => 19700, 'version' => 2]);
    withLockTimeout();
    $set = fn () => app(FarmService::class)->setSeasonPurchasePrice(actor(), $s, $f, Money::parsePositive('198'), null, 1);
    expect($set)->toThrow(ConcurrentModification::class);
    $b->commit();
    expect($set)->toThrow(StaleVersion::class)->and(FarmSeasonPrice::sole()->purchase_price_per_kg->piasters)->toBe(19700);
});
