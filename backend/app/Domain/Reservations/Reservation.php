<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Domain\Customers\Customer;
use App\Domain\Groups\GroupMember;
use App\Domain\Seasons\Season;
use App\Domain\Shared\HasReference;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use App\Support\ShareFraction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One share of a cow booked by a customer, for themselves or someone else.
 *
 * @property int $id
 * @property int $season_id
 * @property int $customer_id
 * @property string|null $beneficiary_name
 * @property int $share_numerator
 * @property int $share_denominator
 * @property int $share_units
 * @property ReservationStatus $status
 * @property CarbonImmutable|null $cancelled_at
 * @property int|null $cancelled_by_user_id
 * @property string|null $cancel_reason
 * @property string|null $notes
 * @property Money $kept_amount what the business keeps of a cancelled reservation's money (D-27)
 * @property string|null $kept_reason
 * @property CarbonImmutable|null $kept_set_at
 * @property int|null $kept_set_by_user_id
 * @property int $version
 * @property-read Season $season
 * @property-read Customer $customer
 * @property-read GroupMember|null $activeMembership
 */
#[Unguarded]
class Reservation extends Model
{
    use HasReference;

    protected static function referencePrefix(): string
    {
        return 'RES';
    }

    public function share(): ShareFraction
    {
        return ShareFraction::of($this->share_numerator, $this->share_denominator);
    }

    public function isActive(): bool
    {
        return $this->status === ReservationStatus::Active;
    }

    /** @return BelongsTo<Season, $this> */
    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasMany<GroupMember, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(GroupMember::class);
    }

    /** @return HasOne<GroupMember, $this> */
    public function activeMembership(): HasOne
    {
        return $this->hasOne(GroupMember::class)->whereNull('ended_at');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => ReservationStatus::class,
            'cancelled_at' => 'immutable_datetime',
            'kept_amount' => MoneyCast::class,
            'kept_set_at' => 'immutable_datetime',
        ];
    }
}
