<?php

declare(strict_types=1);

namespace App\Support\Casts;

use App\Support\WeightKg;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** @implements CastsAttributes<WeightKg, WeightKg> */
final class WeightKgCast implements CastsAttributes, SerializesCastableAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?WeightKg
    {
        return $value === null ? null : WeightKg::fromDecimalString((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return match (true) {
            $value === null => null,
            $value instanceof WeightKg => $value->toDecimalString(),
            default => throw new InvalidArgumentException("[{$key}] must be a WeightKg value or null."),
        };
    }

    /** The stored value: Livewire forms are filled from the model's array and can't hold objects. */
    public function serialize(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $this->set($model, $key, $value, $attributes);
    }
}
