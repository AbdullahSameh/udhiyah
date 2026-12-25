<?php

declare(strict_types=1);

namespace App\Domain\Farms;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string|null $phone free text: a farm owner isn't a customer (A-5)
 * @property string|null $notes
 * @property CarbonImmutable|null $archived_at
 */
#[Unguarded]
class FarmOwner extends Model
{
    /** @return HasMany<Farm, $this> */
    public function farms(): HasMany
    {
        return $this->hasMany(Farm::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'archived_at' => 'immutable_datetime',
        ];
    }
}
