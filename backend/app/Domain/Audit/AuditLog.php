<?php

declare(strict_types=1);

namespace App\Domain\Audit;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One recorded action. The database refuses to change or delete a row.
 *
 * @property int $id
 * @property int|null $actor_user_id
 * @property string $channel
 * @property string $action
 * @property string $entity_type
 * @property int|null $entity_id
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property string|null $reason
 * @property int|null $draft_id
 * @property int|null $operation_id the same for everything one transaction wrote; null for entries from before M3.1
 * @property Carbon $created_at
 */
#[Unguarded]
class AuditLog extends Model
{
    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
