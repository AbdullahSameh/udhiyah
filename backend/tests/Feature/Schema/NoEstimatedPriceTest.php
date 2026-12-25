<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

it('has no estimated/min/max price columns anywhere (BD-02)', function () {
    expect(DB::select("select table_name, column_name from information_schema.columns where table_schema = 'public'
        and (column_name ilike '%estimat%' or column_name ilike '%min_price%' or column_name ilike '%max_price%')"))->toBe([]);
});
it('stores no reference column anywhere (A-9)', function () {
    expect(DB::select("select table_name from information_schema.columns where table_schema = 'public' and column_name = 'reference'"))->toBe([]);
});
