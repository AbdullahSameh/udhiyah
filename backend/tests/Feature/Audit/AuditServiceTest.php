<?php

declare(strict_types=1);

use App\Domain\Audit\AuditService;
use App\Domain\Shared\ActorContext;

it('records actor, channel, entity, diff and reason', function () {
    $u = user();
    $log = app(AuditService::class)->record(ActorContext::panel($u), 'test.action', 'season', 42, ['a' => 1], ['a' => 2], 'سبب');
    expect($log->fresh())->actor_user_id->toBe($u->id)->channel->toBe('panel')->action->toBe('test.action')
        ->entity_type->toBe('season')->entity_id->toBe(42)->before->toBe(['a' => 1])->after->toBe(['a' => 2])->reason->toBe('سبب');
});
it('records the Telegram draft and the time', function () {
    $this->freezeSecond();
    $log = app(AuditService::class)->record(ActorContext::telegram(user(), 950), 'x', 'season', null);
    expect($log->created_at->equalTo(now()))->toBeTrue()
        ->and($log->fresh())->channel->toBe('telegram')->draft_id->toBe(950)->entity_id->toBeNull()
        ->and($log->fresh()->created_at->equalTo(now()))->toBeTrue();
});
