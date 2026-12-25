<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('rejects a second price for the same farm and season, and an order without a price record (D-17)', function () {
    $s = season();
    farmPrice($s, farm(), '197');
    expect(fn () => DB::table('farm_season_prices')->insert(['season_id' => $s->id, 'farm_id' => farm()->id, 'purchase_price_per_kg' => 19800]))->toThrow(QueryException::class, '23505')
        ->and(fn () => DB::table('farm_orders')->insert(['season_id' => $s->id, 'farm_id' => farm('مزرعة البركة')->id, 'agreed_count' => 1]))->toThrow(QueryException::class, '23503');
});
it('rejects a cow whose season or farm differs from its order, and a repeated tag', function () {
    $o = farmOrder($s = season(2027), farmName: 'مزرعة الخير');
    $other = season(2028);
    $baraka = farm('مزرعة البركة');
    $row = ['season_id' => $s->id, 'farm_id' => $o->farm_id, 'farm_order_id' => $o->id, 'tag' => 'A-12'];
    DB::table('cows')->insert($row);
    expect(fn () => DB::table('cows')->insert(['season_id' => $other->id] + $row))->toThrow(QueryException::class, '23503')
        ->and(fn () => DB::table('cows')->insert(['farm_id' => $baraka->id] + $row))->toThrow(QueryException::class, '23503')
        ->and(fn () => DB::table('cows')->insert($row))->toThrow(QueryException::class, '23505');
});
