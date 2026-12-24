<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Unit', 'Arch');
pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

// Deferred constraint triggers and cross-connection locks only act on a real COMMIT.
pest()->extend(TestCase::class)->use(DatabaseTruncation::class)->in('Db', 'Concurrency');
