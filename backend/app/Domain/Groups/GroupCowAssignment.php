<?php

declare(strict_types=1);

namespace App\Domain\Groups;

use App\Domain\Farms\Cow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The cow a group had from started_at until ended_at.
 *
 * @property int $id
 * @property int $group_id
 * @property int $cow_id
 * @property int $season_id
 * @property CarbonImmutable $started_at
 * @property int|null $started_by_user_id
 * @property CarbonImmutable|null $ended_at null while the cow belongs to the group
 * @property int|null $ended_by_user_id
 * @property string|null $end_reason unassigned or replaced
 * @property-read CowGroup $group
 * @property-read Cow $cow
 */
#[Unguarded]
class GroupCowAssignment extends Model
{
    public $timestamps = false;

    /** @return BelongsTo<CowGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(CowGroup::class, 'group_id');
    }

    /** @return BelongsTo<Cow, $this> */
    public function cow(): BelongsTo
    {
        return $this->belongsTo(Cow::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['started_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime'];
    }
}
