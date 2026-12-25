<?php

declare(strict_types=1);

namespace App\Domain\Farms;

use App\Domain\Seasons\Season;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What the farm is paid per kilogram for every cow of one season (D-17).
 *
 * @property int $id
 * @property int $season_id
 * @property int $farm_id
 * @property Money|null $purchase_price_per_kg null until it is agreed
 * @property CarbonImmutable|null $price_set_at
 * @property int|null $price_set_by_user_id
 * @property int $version
 * @property-read Season $season
 * @property-read Farm $farm
 */
#[Unguarded]
class FarmSeasonPrice extends Model
{
    /** Reads the stored price, or an unsaved one without a value when there is none yet. */
    public static function forFarm(int $seasonId, int $farmId): self
    {
        $key = ['season_id' => $seasonId, 'farm_id' => $farmId];

        return self::query()->where($key)->first() ?? new self([...$key, 'purchase_price_per_kg' => null, 'version' => 1]);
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

    /** @return HasMany<FarmSeasonPriceChange, $this> */
    public function changes(): HasMany
    {
        return $this->hasMany(FarmSeasonPriceChange::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'purchase_price_per_kg' => MoneyCast::class,
            'price_set_at' => 'immutable_datetime',
        ];
    }
}
