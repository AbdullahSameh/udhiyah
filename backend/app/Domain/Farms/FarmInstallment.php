<?php

declare(strict_types=1);

namespace App\Domain\Farms;

use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A planned payment to a farm. It is a reminder, not money paid.
 *
 * @property int $id
 * @property int $farm_order_id
 * @property int $season_id
 * @property int $seq
 * @property CarbonImmutable|null $due_on
 * @property Money|null $planned_amount
 * @property string|null $notes
 * @property-read FarmOrder $order
 */
#[Unguarded]
class FarmInstallment extends Model
{
    /** @return BelongsTo<FarmOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(FarmOrder::class, 'farm_order_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'due_on' => 'immutable_date',
            'planned_amount' => MoneyCast::class,
        ];
    }
}
