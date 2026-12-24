<?php

declare(strict_types=1);

namespace App\Domain\Audit;

use App\Domain\Shared\ActorContext;

final class AuditService
{
    /**
     * Call it inside the transaction that makes the change, so both are saved or neither is.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(
        ActorContext $actor,
        string $action,
        string $entityType,
        ?int $entityId,
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null,
    ): AuditLog {
        return AuditLog::create([
            'actor_user_id' => $actor->user->id,
            'channel' => $actor->channel->value,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
            'draft_id' => $actor->draftId,
            'created_at' => now(),
        ]);
    }
}
