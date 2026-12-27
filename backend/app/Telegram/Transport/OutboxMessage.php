<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

use App\Domain\Team\TeamGroup;
use App\Domain\Team\TeamGroupStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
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
 * @property int|null $draft_id the operation a message in the group is about
 */
#[Unguarded]
class OutboxMessage extends Model
{
    /** How the key of the message begins that says a group is paused. */
    public const string PAUSED = 'group:paused:';

    public $timestamps = false;

    protected $table = 'telegram_outbox';

    /**
     * To a group only while it is the linked one and isn't paused: otherwise people who aren't users could read it. Only
     * that it is paused is said, and a press is answered to the person alone.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function sendable(Builder $query): void
    {
        $query->where('status', OutboxStatus::Pending)->whereNot(fn (Builder $held) => $held
            ->where('chat_id', '<', 0)
            ->whereNotIn('chat_id', TeamGroup::query()->whereNotNull('chat_id')->where('status', '!=', TeamGroupStatus::Paused)->select('chat_id'))
            ->whereIn('operation', [OutboxOperation::Send, OutboxOperation::Edit])
            ->where('dedupe_key', 'not like', self::PAUSED.'%'));
    }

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
