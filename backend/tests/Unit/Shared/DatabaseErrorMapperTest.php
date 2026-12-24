<?php

declare(strict_types=1);

use App\Domain\Shared\DatabaseErrorMapper;
use App\Domain\Shared\Exceptions\ConcurrentModification;

it('maps lock timeouts, serialization failures and deadlocks', fn (string $s) => expect(DatabaseErrorMapper::map(queryException($s)))->toBeInstanceOf(ConcurrentModification::class))
    ->with(['55P03', '40001', '40P01']);
it('ignores unknown states', fn () => expect(DatabaseErrorMapper::map(queryException('42P01')))->toBeNull());
