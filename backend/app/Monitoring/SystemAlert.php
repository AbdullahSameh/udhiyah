<?php

declare(strict_types=1);

namespace App\Monitoring;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A technical problem, open until it is over.
 *
 * @property int $id
 * @property AlertKind $kind
 * @property int $count
 * @property CarbonImmutable $opened_at
 * @property CarbonImmutable $told_at
 * @property CarbonImmutable|null $reopened_at it came back shortly after its end, and nobody was told yet
 * @property CarbonImmutable|null $closed_at
 */
#[Unguarded]
class SystemAlert extends Model
{
    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => AlertKind::class,
            'opened_at' => 'immutable_datetime',
            'told_at' => 'immutable_datetime',
            'reopened_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }
}
