<?php

declare(strict_types=1);

namespace App\Domain\Farms;

use App\Models\User;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change of a farm's price for a season. The database refuses to change or delete a row.
 *
 * @property int $id
 * @property int $farm_season_price_id
 * @property Money|null $old_price_per_kg
 * @property Money|null $new_price_per_kg
 * @property string|null $reason
 * @property array<string, mixed>|null $impact
 * @property int $changed_by_user_id
 * @property CarbonImmutable $changed_at
 * @property-read FarmSeasonPrice $seasonPrice
 * @property-read User $changedBy
 */
#[Unguarded]
class FarmSeasonPriceChange extends Model
{
    public $timestamps = false;

    /** @return BelongsTo<FarmSeasonPrice, $this> */
    public function seasonPrice(): BelongsTo
    {
        return $this->belongsTo(FarmSeasonPrice::class, 'farm_season_price_id');
    }

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'old_price_per_kg' => MoneyCast::class,
            'new_price_per_kg' => MoneyCast::class,
            'impact' => 'array',
            'changed_at' => 'immutable_datetime',
        ];
    }
}
