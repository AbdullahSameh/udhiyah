<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * Something the bot has to say.
 *
 * @property int $id
 * @property int $chat_id
 * @property OutboxOperation $operation
 * @property array<string, mixed> $payload the parameters of the call
 * @property string $dedupe_key
 * @property OutboxStatus $status
 * @property int $attempts
 * @property CarbonImmutable $next_attempt_at
 * @property int|null $telegram_message_id
 * @property string|null $last_error
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $sent_at
 */
#[Unguarded]
class OutboxMessage extends Model
{
    public $timestamps = false;

    protected $table = 'telegram_outbox';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'operation' => OutboxOperation::class,
            'payload' => 'array',
            'status' => OutboxStatus::class,
            'next_attempt_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
        ];
    }
}
