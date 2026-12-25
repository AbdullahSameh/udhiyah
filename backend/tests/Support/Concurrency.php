<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** A second session on the test database: "the other person" in a race. */
function secondConnection(): Connection
{
    config(['database.connections.pgsql_b' => config('database.connections.pgsql')]);

    return DB::connection('pgsql_b');
}

/** Makes this session give up quickly on a lock the other one holds, instead of waiting for it. */
function withLockTimeout(string $timeout = '200ms'): void
{
    DB::statement("SET lock_timeout = '{$timeout}'");
}
