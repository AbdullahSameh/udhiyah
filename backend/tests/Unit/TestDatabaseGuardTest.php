<?php

declare(strict_types=1);

use Tests\Support\TestDatabaseGuard;

it('accepts only a pgsql database whose name ends in _test', function () {
    TestDatabaseGuard::assertSafe('pgsql', 'udhiyah_test');
    expect(true)->toBeTrue();
});

it('refuses anything else', function (string $driver, string $db) {
    expect(fn () => TestDatabaseGuard::assertSafe($driver, $db))->toThrow(RuntimeException::class);
})->with([['pgsql', 'udhiyah'], ['sqlite', ':memory:'], ['pgsql', 'udhiyah_test_backup']]);
