<?php

declare(strict_types=1);

namespace App\Domain\Users;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A code waiting to be used. Only its hash is kept.
 *
 * @property int $id
 * @property int $user_id
 * @property string $code_hash
 * @property CarbonImmutable $expires_at
 * @property-read User $user
 */
#[Unguarded]
class TelegramLinkCode extends Model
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
        return ['expires_at' => 'immutable_datetime'];
    }
}
