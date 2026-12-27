<?php

declare(strict_types=1);

use App\Domain\Audit\AuditLog;
use App\Telegram\Group\AnnouncedOperation;
use App\Telegram\Transport\OutboxMessage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;

it('announces once when two runs meet', function () {
    Queue::fake();
    $u = user();
    linkTeamGroup($u);
    season();
    $operation = (int) AuditLog::where('action', 'season.created')->value('operation_id');
    $b = secondConnection();
    $b->beginTransaction();
    $b->table('announced_operations')->insert(['operation_id' => $operation, 'announced_at' => now()]);

    withLockTimeout();
    expect(fn () => announce())->not->toThrow(QueryException::class)->and(OutboxMessage::count())->toBe(0);
    $b->commit();

    announce();
    expect(OutboxMessage::count())->toBe(0)->and(AnnouncedOperation::where('operation_id', $operation)->count())->toBe(1);
});
