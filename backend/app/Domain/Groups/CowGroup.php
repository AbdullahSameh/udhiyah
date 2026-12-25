<?php

declare(strict_types=1);

namespace App\Domain\Groups;

use App\Domain\Farms\Cow;
use App\Domain\Seasons\Season;
use App\Domain\Shared\HasReference;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

/**
 * People who share one cow. It exists before any cow or farm order does (BD-06).
 *
 * @property int $id
 * @property int $season_id
 * @property GroupStatus $status
 * @property string|null $notes
 * @property int $version
 * @property-read Season $season
 * @property-read Collection<int, GroupMember> $activeMembers
 * @property-read Cow|null $activeCow
 */
#[Unguarded]
class CowGroup extends Model
{
    use HasReference;

    protected static function referencePrefix(): string
    {
        return 'GRP';
    }

    public function isOpen(): bool
    {
        return $this->status === GroupStatus::Open;
    }

    /** @return BelongsTo<Season, $this> */
    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }

    /** @return HasMany<GroupMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(GroupMember::class, 'group_id');
    }

    /** @return HasMany<GroupMember, $this> */
    public function activeMembers(): HasMany
    {
        return $this->members()->whereNull('ended_at');
    }

    /** @return HasMany<GroupCowAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(GroupCowAssignment::class, 'group_id');
    }

    /** @return HasOneThrough<Cow, GroupCowAssignment, $this> */
    public function activeCow(): HasOneThrough
    {
        return $this->hasOneThrough(Cow::class, GroupCowAssignment::class, 'group_id', 'id', 'id', 'cow_id')
            ->whereNull('group_cow_assignments.ended_at');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => GroupStatus::class];
    }
}
