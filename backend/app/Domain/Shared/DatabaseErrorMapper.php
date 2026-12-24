<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use App\Domain\Shared\Exceptions\ConcurrentModification;
use App\Support\Exceptions\UserFacingException;
use Illuminate\Database\QueryException;

/** Turns errors the database raises on purpose into messages a user can act on. */
final class DatabaseErrorMapper
{
    /** @var array<array-key, class-string<UserFacingException>> by SQLSTATE */
    private const array STATES = [
        '55P03' => ConcurrentModification::class, // lock timeout
        '40001' => ConcurrentModification::class, // serialization failure
        '40P01' => ConcurrentModification::class, // deadlock
    ];

    public static function map(QueryException $e): ?UserFacingException
    {
        $class = self::STATES[$e->errorInfo[0] ?? ''] ?? null;

        return $class === null ? null : new $class(previous: $e);
    }
}
