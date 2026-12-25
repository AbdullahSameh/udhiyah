<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('stores no balance anywhere (D-08, D-22)', function () {
    expect(Schema::hasTable('financial_transactions'))->toBeTrue()
        ->and(DB::select("select table_name, column_name from information_schema.columns where table_schema = 'public'
            and column_name ~ '(balance|remaining|overpaid|net_paid|paid_total|credit)' and column_name not like 'opening_balance%'"))->toBe([]);
});
