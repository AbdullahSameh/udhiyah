<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Audit\AuditService;
use App\Domain\Shared\Exceptions\ConcurrentModification;
use App\Domain\Shared\Transactions;
use Illuminate\Database\QueryException;

it('rolls back and rethrows mapped errors', function () {
    expect(fn () => Transactions::run(function () {
        app(AuditService::class)->record(actor(), 'x', 'season', 1);
        throw queryException('55P03');
    }))->toThrow(ConcurrentModification::class);
    expect(AuditLog::count())->toBe(0);
});

it('maps concurrency errors inside a nested transaction too', function (string $state, string $message) {
    // Laravel turns these into a DeadlockException when a transaction is already open.
    expect(fn () => Transactions::run(fn () => Transactions::run(fn () => throw queryException($state, $message))))
        ->toThrow(ConcurrentModification::class);
})->with([['40001', 'could not serialize access'], ['40P01', 'deadlock detected']]);

it('leaves unknown database errors and other exceptions alone', function () {
    expect(fn () => Transactions::run(fn () => throw queryException('42P01')))->toThrow(QueryException::class)
        ->and(fn () => Transactions::run(fn () => throw new LogicException('bug')))->toThrow(LogicException::class, 'bug')
        ->and(Transactions::run(fn () => 'result'))->toBe('result');
});
