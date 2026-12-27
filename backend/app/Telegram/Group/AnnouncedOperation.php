<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Telegram\Transport\OutboxMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An operation the group was told about, or that is nothing to tell.
 *
 * @property int $operation_id
 * @property int|null $outbox_id
 * @property CarbonImmutable $announced_at
 * @property-read OutboxMessage|null $message
 */
#[Unguarded]
class AnnouncedOperation extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'operation_id';

    /** @return BelongsTo<OutboxMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(OutboxMessage::class, 'outbox_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['announced_at' => 'immutable_datetime'];
    }
}
