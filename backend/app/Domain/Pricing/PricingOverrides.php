<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

use App\Domain\Farms\Cow;
use App\Domain\Farms\FarmSeasonPrice;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonPriceField;
use App\Support\Money;
use App\Support\WeightKg;

/** One "what if" value for a preview. A null value means "what if it were cleared". Nothing is saved. */
final readonly class PricingOverrides
{
    /**
     * @param  array<string, ?Money>  $seasonPrices  by SeasonPriceField value
     * @param  array<string, ?Money>  $farmPrices  by season and farm id
     * @param  array<int, ?WeightKg>  $weights  by cow id
     */
    private function __construct(private array $seasonPrices = [], private array $farmPrices = [], private array $weights = []) {}

    public static function none(): self
    {
        return new self;
    }

    /**
     * Changes nothing: the farms' current prices, read at once for many cows or orders.
     *
     * @param  array<int>  $seasonIds
     */
    public static function currentFarmPrices(array $seasonIds): self
    {
        return new self(farmPrices: FarmSeasonPrice::query()->whereIn('season_id', $seasonIds)->get()
            ->mapWithKeys(fn (FarmSeasonPrice $price) => ["{$price->season_id}:{$price->farm_id}" => $price->purchase_price_per_kg])->all());
    }

    public static function forSeasonPrice(SeasonPriceField $field, ?Money $value): self
    {
        return new self(seasonPrices: [$field->value => $value]);
    }

    public static function forFarmSeasonPrice(int $seasonId, int $farmId, ?Money $pricePerKg): self
    {
        return new self(farmPrices: ["{$seasonId}:{$farmId}" => $pricePerKg]);
    }

    public static function forCowWeight(int $cowId, ?WeightKg $weight): self
    {
        return new self(weights: [$cowId => $weight]);
    }

    public function seasonPrice(Season $season, SeasonPriceField $field): ?Money
    {
        return array_key_exists($field->value, $this->seasonPrices) ? $this->seasonPrices[$field->value] : $season->price($field);
    }

    public function purchasePrice(int $seasonId, int $farmId): ?Money
    {
        $key = "{$seasonId}:{$farmId}";

        return array_key_exists($key, $this->farmPrices)
            ? $this->farmPrices[$key]
            : FarmSeasonPrice::forFarm($seasonId, $farmId)->purchase_price_per_kg;
    }

    public function weight(Cow $cow): ?WeightKg
    {
        return array_key_exists($cow->id, $this->weights) ? $this->weights[$cow->id] : $cow->weight_kg;
    }
}
