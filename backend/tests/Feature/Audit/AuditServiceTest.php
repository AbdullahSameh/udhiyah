<?php

declare(strict_types=1);

use App\Domain\Audit\AuditService;
use App\Domain\Drafts\DraftType;
use App\Domain\Shared\ActorContext;

it('records actor, channel, entity, diff and reason', function () {
    $u = user();
    $log = app(AuditService::class)->record(ActorContext::panel($u), 'test.action', 'season', 42, ['a' => 1], ['a' => 2], 'سبب');
    expect($log->fresh())->actor_user_id->toBe($u->id)->channel->toBe('panel')->action->toBe('test.action')
        ->entity_type->toBe('season')->entity_id->toBe(42)->before->toBe(['a' => 1])->after->toBe(['a' => 2])->reason->toBe('سبب');
});
it('records the Telegram draft and the time', function () {
    $this->freezeSecond();
    $draft = draft(DraftType::CustomerCreate);
    $log = app(AuditService::class)->record(ActorContext::telegram(user(), $draft->id), 'x', 'season', null);
    expect($log->created_at->equalTo(now()))->toBeTrue()
        ->and($log->fresh())->channel->toBe('telegram')->draft_id->toBe($draft->id)->entity_id->toBeNull()
        ->and($log->fresh()->created_at->equalTo(now()))->toBeTrue();
});

it('records what the system did by itself, without a user', function () {
    $log = app(AuditService::class)->recordSystem('draft.expired', 'operation_draft', 5, ['version' => 1]);

    expect($log->refresh())->actor_user_id->toBeNull()->channel->toBe('system')->entity_id->toBe(5)->after->toBe(['version' => 1]);
});
