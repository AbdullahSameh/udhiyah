<?php

declare(strict_types=1);

namespace App\Domain\Team;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The one Telegram group of the team. There is always exactly one row: read it with TeamGroupService::get().
 *
 * @property int $id
 * @property int|null $chat_id null exactly while no group is linked
 * @property string|null $title
 * @property TeamGroupStatus $status
 * @property string $locale
 * @property string $summary_at the time in Cairo, such as 22:00
 * @property int $overdue_hours
 * @property string|null $code_hash
 * @property CarbonImmutable|null $code_expires_at
 * @property int|null $linked_by_user_id
 * @property CarbonImmutable|null $linked_at
 * @property CarbonImmutable|null $last_summary_at
 * @property-read User|null $linkedBy
 */
#[Unguarded]
class TeamGroup extends Model
{
    public const int ID = 1;

    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'team_group';

    /** @return BelongsTo<User, $this> */
    public function linkedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'linked_by_user_id');
    }

    public function isActive(): bool
    {
        return $this->status === TeamGroupStatus::Active;
    }

    /** @return Attribute<string, string> */
    protected function summaryAt(): Attribute
    {
        return Attribute::get(fn (string $time): string => substr($time, 0, 5));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => TeamGroupStatus::class,
            'code_expires_at' => 'immutable_datetime',
            'linked_at' => 'immutable_datetime',
            'last_summary_at' => 'immutable_datetime',
        ];
    }
}
