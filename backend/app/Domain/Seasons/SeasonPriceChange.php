<?php

declare(strict_types=1);

namespace App\Domain\Seasons;

use App\Models\User;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change of the selling price or the slaughtering fee. The database refuses to change or delete a row.
 *
 * @property int $id
 * @property int $season_id
 * @property SeasonPriceField $field
 * @property Money|null $old_value
 * @property Money|null $new_value
 * @property string|null $reason
 * @property array<string, mixed>|null $impact
 * @property int $changed_by_user_id
 * @property CarbonImmutable $changed_at
 * @property-read User $changedBy
 */
#[Unguarded]
class SeasonPriceChange extends Model
{
    public $timestamps = false;

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'field' => SeasonPriceField::class,
            'old_value' => MoneyCast::class,
            'new_value' => MoneyCast::class,
            'impact' => 'array',
            'changed_at' => 'immutable_datetime',
        ];
    }
}
