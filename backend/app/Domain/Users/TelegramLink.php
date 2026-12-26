<?php

declare(strict_types=1);

namespace App\Domain\Users;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The Telegram account a user writes from.
 *
 * @property int $id
 * @property int $user_id
 * @property int $telegram_user_id
 * @property string|null $telegram_name
 * @property CarbonImmutable $linked_at
 * @property-read User $user
 */
#[Unguarded]
class TelegramLink extends Model
{
    public $timestamps = false;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['linked_at' => 'immutable_datetime'];
    }
}
