<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('enforces phone rules in the database', function () {
    $c = customer('01112345678', secondPhone: '01012345678');
    expect(fn () => DB::table('customer_phones')->insert(['customer_id' => $c->id, 'phone_e164' => '+201212345678', 'is_primary' => false]))->toThrow(QueryException::class, 'UD001')
        ->and(fn () => DB::table('customers')->insert(['name' => 'بلا رقم']))->toThrow(QueryException::class, 'UD002')
        ->and(fn () => DB::table('customer_phones')->where('customer_id', $c->id)->update(['is_primary' => true]))->toThrow(QueryException::class, '23505')
        ->and(fn () => DB::table('customers')->where('id', $c->id)->delete())->toThrow(QueryException::class, '23503');
});
