<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('stores a kept amount only on a cancelled reservation and with a reason', function (array $values) {
    $r = reservation(season(), customer());

    expect(fn () => DB::table('reservations')->where('id', $r->id)->update($values))->toThrow(QueryException::class, '23514');
})->with([
    'negative' => [['status' => 'cancelled', 'cancelled_at' => '2026-12-20', 'kept_amount' => -1, 'kept_reason' => 'x']],
    'on an active reservation' => [['kept_amount' => 100, 'kept_reason' => 'x']],
    'without a reason' => [['status' => 'cancelled', 'cancelled_at' => '2026-12-20', 'kept_amount' => 100]],
]);
