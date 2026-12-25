<?php

declare(strict_types=1);

namespace App\Domain\Farms;

use App\Domain\Seasons\Season;
use App\Domain\Shared\HasReference;
use App\Support\Money;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A number of cows agreed with a farm for a season. It has no price of its own (D-17) and no status (D-28).
 *
 * @property int $id
 * @property int $season_id
 * @property int $farm_id
 * @property int $agreed_count 0 when the order was called off
 * @property string|null $notes
 * @property int $version
 * @property-read Season $season
 * @property-read Farm $farm
 * @property-read Collection<int, Cow> $registeredCows
 */
#[Unguarded]
class FarmOrder extends Model
{
    use HasReference;

    protected static function referencePrefix(): string
    {
        return 'FO';
    }

    public function agreedPrice(): ?Money
    {
        return FarmSeasonPrice::forFarm($this->season_id, $this->farm_id)->purchase_price_per_kg;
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

    /** @return HasMany<Cow, $this> */
    public function cows(): HasMany
    {
        return $this->hasMany(Cow::class);
    }

    /**
     * The cows that count and are paid for.
     *
     * @return HasMany<Cow, $this>
     */
    public function registeredCows(): HasMany
    {
        return $this->hasMany(Cow::class)->whereNull('removed_at');
    }

    /** @return HasMany<FarmInstallment, $this> */
    public function installments(): HasMany
    {
        return $this->hasMany(FarmInstallment::class);
    }

    /** @return HasMany<FarmOrderAmendment, $this> */
    public function amendments(): HasMany
    {
        return $this->hasMany(FarmOrderAmendment::class);
    }
}
