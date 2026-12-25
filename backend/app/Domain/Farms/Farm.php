<?php

declare(strict_types=1);

namespace App\Domain\Farms;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * @property int $id
 * @property int $farm_owner_id
 * @property string $name
 * @property string|null $location
 * @property string|null $notes
 * @property CarbonImmutable|null $archived_at
 * @property-read FarmOwner $owner
 */
#[Unguarded]
class Farm extends Model
{
    /** @return BelongsTo<FarmOwner, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(FarmOwner::class, 'farm_owner_id');
    }

    /** @return HasMany<FarmSeasonPrice, $this> */
    public function seasonPrices(): HasMany
    {
        return $this->hasMany(FarmSeasonPrice::class);
    }

    /** @return HasMany<FarmOrder, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(FarmOrder::class);
    }

    /** @return HasManyThrough<FarmSeasonPriceChange, FarmSeasonPrice, $this> */
    public function priceChanges(): HasManyThrough
    {
        return $this->hasManyThrough(FarmSeasonPriceChange::class, FarmSeasonPrice::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'archived_at' => 'immutable_datetime',
        ];
    }
}
