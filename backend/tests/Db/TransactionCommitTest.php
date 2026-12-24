<?php

declare(strict_types=1);

use App\Domain\Shared\Exceptions\ConcurrentModification;
use App\Domain\Shared\Transactions;
use Illuminate\Support\Facades\DB;

it('maps errors raised by deferred triggers at COMMIT', function () {
    DB::unprepared(<<<'SQL'
        CREATE TEMP TABLE late_check (id int);
        CREATE FUNCTION pg_temp.fail_late() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN RAISE EXCEPTION 'late' USING ERRCODE = '55P03'; END $$;
        CREATE CONSTRAINT TRIGGER late_check_trigger AFTER INSERT ON late_check
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION pg_temp.fail_late();
        SQL);

    expect(fn () => Transactions::run(fn () => DB::table('late_check')->insert(['id' => 1])))->toThrow(ConcurrentModification::class)
        ->and(DB::table('late_check')->count())->toBe(0)
        ->and(DB::transactionLevel())->toBe(0);
});
