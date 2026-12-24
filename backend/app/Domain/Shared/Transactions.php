<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;

final class Transactions
{
    /**
     * Runs $fn in one transaction. Database errors a user can act on come out as UserFacingException.
     *
     * @template T
     *
     * @param  Closure(): T  $fn
     * @return T
     */
    public static function run(Closure $fn): mixed
    {
        try {
            return DB::transaction($fn);
        } catch (PDOException $e) {
            throw DatabaseErrorMapper::map(self::asQueryException($e)) ?? $e;
        }
    }

    /** Laravel wraps query errors, but not nested deadlocks or errors raised by COMMIT (deferred triggers). */
    private static function asQueryException(PDOException $e): QueryException
    {
        $cause = $e instanceof DeadlockException ? $e->getPrevious() : $e;

        return match (true) {
            $cause instanceof QueryException => $cause,
            $cause instanceof PDOException => new QueryException(DB::getDefaultConnection(), 'COMMIT', [], $cause),
            default => new QueryException(DB::getDefaultConnection(), 'COMMIT', [], $e),
        };
    }
}
