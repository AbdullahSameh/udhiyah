<?php

declare(strict_types=1);

use App\Domain\Shared\ActorContext;
use App\Models\User;
use Illuminate\Database\QueryException;

/** An active user who works in Arabic. */
function user(): User
{
    return User::factory()->create();
}

/** Someone acting in the panel. */
function actor(?User $u = null): ActorContext
{
    return ActorContext::panel($u ?? user());
}

/** A database error as PDO reports it. For 23505/23503, put the constraint name in the message. */
function queryException(string $sqlState, string $message = 'test'): QueryException
{
    $pdo = new class($sqlState, $message) extends PDOException
    {
        public function __construct(string $sqlState, string $message)
        {
            parent::__construct($message);
            $this->code = $sqlState;
            $this->errorInfo = [$sqlState, 7, $message];
        }
    };

    return new QueryException('pgsql', 'select 1', [], $pdo);
}
