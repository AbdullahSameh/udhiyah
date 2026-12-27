<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A photo or PDF in the team group that may be the receipt of an operation. It isn't downloaded until someone says yes.
 *
 * @property int $id
 * @property int $user_id who sent it
 * @property int $chat_id
 * @property int $message_id
 * @property string $file_id
 * @property string|null $album
 * @property bool $is_too_big
 * @property bool $is_refused someone said that it isn't the receipt of an operation
 * @property int|null $draft_id the operation that asks about it
 * @property CarbonImmutable $sent_at by the time of Telegram
 * @property CarbonImmutable $created_at
 */
#[Unguarded]
class HeldPhoto extends Model
{
    public $timestamps = false;

    protected $table = 'telegram_held_photos';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_too_big' => 'boolean', 'is_refused' => 'boolean', 'sent_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }
}
