<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

final class TestDatabaseGuard
{
    public static function assertSafe(string $driver, string $database): void
    {
        if ($driver !== 'pgsql' || preg_match('/^[a-z0-9_]+_test$/D', $database) !== 1) {
            throw new RuntimeException("Refusing to run tests on [{$driver}:{$database}]: use a pgsql database whose name ends in _test.");
        }
    }
}
