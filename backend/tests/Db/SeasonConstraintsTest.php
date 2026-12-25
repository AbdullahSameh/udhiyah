<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('refuses impossible season values in the database', function (array $values) {
    $s = season();
    expect(fn () => DB::table('seasons')->where('id', $s->id)->update($values))->toThrow(QueryException::class, '23514');
})->with([
    'zero selling price' => [['selling_price_per_kg' => 0]],
    'negative fee' => [['slaughter_fee_per_cow' => -1]],
    'closed without a date' => [['status' => 'closed']],
    'ends before it starts' => [['starts_on' => '2027-06-01', 'ends_on' => '2027-05-01']],
]);
it('keeps one current season and an unchangeable price history', function () {
    season(2027, priceEgp: '200');
    $other = season(2028);
    expect(fn () => DB::table('seasons')->where('id', $other->id)->update(['is_current' => true]))->toThrow(QueryException::class, '23505')
        ->and(fn () => DB::table('season_price_changes')->delete())->toThrow(QueryException::class, 'UD020');
});
