<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('rejects an invalid share stored directly', function () {
    $s = season();
    $c = customer();
    expect(fn () => DB::table('reservations')->insert(['season_id' => $s->id, 'customer_id' => $c->id, 'share_numerator' => 1, 'share_denominator' => 8, 'share_units' => 52, 'status' => 'active']))
        ->toThrow(QueryException::class, '23514');
});
it('stores only matching units and a complete cancellation', function (array $values) {
    $r = reservation(season(), customer(), '1/4');
    expect(fn () => DB::table('reservations')->where('id', $r->id)->update($values))->toThrow(QueryException::class, '23514');
})->with([
    'units of another share' => [['share_units' => 210]],
    'less than a seventh' => [['share_numerator' => 0, 'share_units' => 0]],
    'more than a cow' => [['share_numerator' => 5, 'share_units' => 525]],
    'cancelled without a date' => [['status' => 'cancelled']],
    'unknown status' => [['status' => 'completed']],
]);
