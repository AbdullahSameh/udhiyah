<?php

declare(strict_types=1);

use App\Support\ShareFraction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('enforces count, capacity and share match in the database', function () {
    $s = season();
    $c = customer();
    $g = group($s);
    $rows = fn (int $units, int $n) => array_map(fn () => ['group_id' => $g->id, 'reservation_id' => reservation($s, $c, ShareFraction::fromUnits($units)->__toString())->id, 'season_id' => $s->id, 'share_units' => $units], range(1, $n));
    DB::table('group_members')->insert($rows(60, 7));
    expect(fn () => DB::table('group_members')->insert($rows(60, 1)))->toThrow(QueryException::class, 'UD010');
    $g2 = group($s);
    DB::table('group_members')->insert(['group_id' => $g2->id, 'reservation_id' => reservation($s, $c, '1/2')->id, 'season_id' => $s->id, 'share_units' => 210]);
    $big = reservation($s, $c, '2/3');
    expect(fn () => DB::table('group_members')->insert(['group_id' => $g2->id, 'reservation_id' => $big->id, 'season_id' => $s->id, 'share_units' => 280]))->toThrow(QueryException::class, 'UD011');
    $g3 = group($s);
    $r = reservation($s, $c, '1/4');
    expect(fn () => DB::table('group_members')->insert(['group_id' => $g3->id, 'reservation_id' => $r->id, 'season_id' => $s->id, 'share_units' => 210]))->toThrow(QueryException::class, 'UD012');
});
it('never leaves a cancelled reservation in a group', function () {
    $s = season();
    $g = group($s);
    $r = reservation($s, customer(), '1/4');
    addMembers($g, [$r]);
    expect(fn () => DB::table('reservations')->where('id', $r->id)->update(['status' => 'cancelled', 'cancelled_at' => now()]))->toThrow(QueryException::class, 'UD013');
});
