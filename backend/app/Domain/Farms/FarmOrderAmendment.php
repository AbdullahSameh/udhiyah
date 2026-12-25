<?php

declare(strict_types=1);

namespace App\Domain\Farms;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change of an order's agreed count. The database refuses to change or delete a row.
 *
 * @property int $id
 * @property int $farm_order_id
 * @property int $old_count
 * @property int $new_count
 * @property string $reason
 * @property int $amended_by_user_id
 * @property CarbonImmutable $amended_at
 */
#[Unguarded]
class FarmOrderAmendment extends Model
{
    public $timestamps = false;

    /** @return BelongsTo<User, $this> */
    public function amendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'amended_by_user_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amended_at' => 'immutable_datetime',
        ];
    }
}
