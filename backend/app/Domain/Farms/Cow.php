<?php

declare(strict_types=1);

namespace App\Domain\Farms;

use App\Domain\Groups\GroupCowAssignment;
use App\Domain\Seasons\Season;
use App\Domain\Shared\HasReference;
use App\Support\Casts\WeightKgCast;
use App\Support\WeightKg;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $season_id
 * @property int $farm_id copied from the order; the database keeps the two equal
 * @property int $farm_order_id
 * @property string|null $tag the farm's own number, unique within the farm and season (D-23)
 * @property WeightKg|null $weight_kg null until it is weighed
 * @property CarbonImmutable|null $weighed_at
 * @property CarbonImmutable|null $removed_at
 * @property int|null $removed_by_user_id
 * @property string|null $removed_reason
 * @property int $version
 * @property-read Season $season
 * @property-read Farm $farm
 * @property-read FarmOrder $order
 * @property-read GroupCowAssignment|null $activeAssignment
 */
#[Unguarded]
class Cow extends Model
{
    use HasReference;

    protected static function referencePrefix(): string
    {
        return 'COW';
    }

    public function isRemoved(): bool
    {
        return $this->removed_at !== null;
    }

    /** @return BelongsTo<Season, $this> */
    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /** @return BelongsTo<FarmOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(FarmOrder::class, 'farm_order_id');
    }

    /** @return HasOne<GroupCowAssignment, $this> */
    public function activeAssignment(): HasOne
    {
        return $this->hasOne(GroupCowAssignment::class)->whereNull('ended_at');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'weight_kg' => WeightKgCast::class,
            'weighed_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime',
        ];
    }
}
