<?php

declare(strict_types=1);

namespace App\Domain\Groups;

use App\Domain\Reservations\Reservation;
use App\Support\ShareFraction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One reservation's stay in a group, from started_at until ended_at.
 *
 * @property int $id
 * @property int $group_id
 * @property int $reservation_id
 * @property int $season_id
 * @property int $share_units
 * @property CarbonImmutable $started_at
 * @property int|null $started_by_user_id
 * @property CarbonImmutable|null $ended_at null while the reservation is in the group
 * @property int|null $ended_by_user_id
 * @property MemberEndReason|null $end_reason
 * @property-read CowGroup $group
 * @property-read Reservation $reservation
 */
#[Unguarded]
class GroupMember extends Model
{
    public $timestamps = false;

    public function share(): ShareFraction
    {
        return ShareFraction::fromUnits($this->share_units);
    }

    /** @return BelongsTo<CowGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(CowGroup::class, 'group_id');
    }

    /** @return BelongsTo<Reservation, $this> */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'end_reason' => MemberEndReason::class,
        ];
    }
}
