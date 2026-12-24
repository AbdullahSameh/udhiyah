<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Tests\Support\TestDatabaseGuard;

abstract class TestCase extends BaseTestCase
{
    /** Runs before any trait can migrate or truncate, so an unsafe database is never touched. */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        // The resolved connection also reflects DB_URL, which overrides the plain settings.
        $connection = $app->make('db')->connection();
        TestDatabaseGuard::assertSafe($connection->getDriverName(), $connection->getDatabaseName());

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }
}
