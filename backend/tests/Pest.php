<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Unit', 'Arch');
pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

// Deferred constraint triggers and cross-connection locks only act on a real COMMIT.
pest()->extend(TestCase::class)->use(DatabaseTruncation::class)->in('Db', 'Concurrency');

pest()->afterEach(function () {
    DB::purge('pgsql_b');
    DB::statement('RESET lock_timeout');
})->in('Concurrency');
