<?php

declare(strict_types=1);

namespace App\Domain\Customers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A number a customer used to have. The database refuses to change or delete a row.
 *
 * @property int $id
 * @property int $customer_id
 * @property string $phone_e164
 * @property bool $was_primary
 * @property CarbonImmutable|null $attached_at
 * @property CarbonImmutable $released_at
 * @property int $released_by_user_id
 * @property string $reason
 */
#[Unguarded]
class CustomerPhoneHistory extends Model
{
    public $timestamps = false;

    protected $table = 'customer_phone_history';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'was_primary' => 'boolean',
            'attached_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
        ];
    }
}
