<?php

declare(strict_types=1);

namespace App\Domain\Customers;

use App\Support\Phone\PhoneNormalizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $customer_id
 * @property string $phone_e164 owned by one customer only
 * @property bool $is_primary
 * @property int|null $created_by_user_id
 * @property CarbonImmutable|null $created_at
 * @property-read Customer $customer
 */
#[Unguarded]
class CustomerPhone extends Model
{
    /** As people write it: 01012345678. */
    public function local(): string
    {
        return PhoneNormalizer::toLocal($this->phone_e164);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'created_at' => 'immutable_datetime'];
    }
}
