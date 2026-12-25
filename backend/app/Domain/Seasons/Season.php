<?php

declare(strict_types=1);

namespace App\Domain\Seasons;

use App\Domain\Farms\FarmSeasonPrice;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property int $year
 * @property CarbonImmutable|null $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property SeasonStatus $status
 * @property bool $is_current
 * @property Money|null $selling_price_per_kg null until it is set
 * @property CarbonImmutable|null $selling_price_set_at
 * @property int|null $selling_price_set_by_user_id
 * @property Money|null $slaughter_fee_per_cow null until it is set; 0 means free
 * @property CarbonImmutable|null $slaughter_fee_set_at
 * @property int|null $slaughter_fee_set_by_user_id
 * @property int $version
 * @property CarbonImmutable|null $closed_at
 * @property int|null $closed_by_user_id
 */
#[Unguarded]
class Season extends Model
{
    /** Same as the column defaults, so a season that was just created is complete in memory. */
    protected $attributes = [
        'status' => SeasonStatus::Open->value,
        'is_current' => false,
        'version' => 1,
    ];

    public function isOpen(): bool
    {
        return $this->status === SeasonStatus::Open;
    }

    public function price(SeasonPriceField $field): ?Money
    {
        return $this->getAttribute($field->value);
    }

    /** @return HasMany<SeasonPriceChange, $this> */
    public function priceChanges(): HasMany
    {
        return $this->hasMany(SeasonPriceChange::class);
    }

    /** @return HasMany<FarmSeasonPrice, $this> */
    public function farmPrices(): HasMany
    {
        return $this->hasMany(FarmSeasonPrice::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'status' => SeasonStatus::class,
            'is_current' => 'boolean',
            'selling_price_per_kg' => MoneyCast::class,
            'selling_price_set_at' => 'immutable_datetime',
            'slaughter_fee_per_cow' => MoneyCast::class,
            'slaughter_fee_set_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }
}
