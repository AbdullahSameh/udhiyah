<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Domain\Audit\AuditService;
use Illuminate\Support\Facades\DB;

function logged(string $action): int
{
    return app(AuditService::class)->recordSystem($action, 'test', 1)->refresh()->operation_id;
}

it('gives everything one transaction saved the same number, and the next one another', function () {
    [$a, $b] = DB::transaction(fn () => [logged('test.a'), logged('test.b')]);
    [$c, $d] = DB::transaction(function () {
        $first = logged('test.c');
        try {
            DB::transaction(function (): never {
                logged('test.lost');
                throw new RuntimeException;
            });
        } catch (RuntimeException) {
        }

        return [$first, logged('test.d')];
    });
    $alone = [logged('test.e'), logged('test.f')];

    expect($a)->toBe($b)->and($c)->toBe($d)->not->toBe($a)
        ->and(array_unique([$a, $c, ...$alone]))->toHaveCount(4)->and(AuditLog::where('action', 'test.lost')->exists())->toBeFalse();
});
