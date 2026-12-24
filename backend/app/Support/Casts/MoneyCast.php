<?php

declare(strict_types=1);

namespace App\Support\Casts;

use App\Support\Money;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** @implements CastsAttributes<Money, Money> */
final class MoneyCast implements CastsAttributes, SerializesCastableAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Money
    {
        return $value === null ? null : Money::fromPiasters((int) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?int
    {
        return match (true) {
            $value === null => null,
            $value instanceof Money => $value->piasters,
            default => throw new InvalidArgumentException("[{$key}] must be a Money value or null."),
        };
    }

    /** The stored value: Livewire forms are filled from the model's array and can't hold objects. */
    public function serialize(Model $model, string $key, mixed $value, array $attributes): ?int
    {
        return $this->set($model, $key, $value, $attributes);
    }
}
