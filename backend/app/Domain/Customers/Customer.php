<?php

declare(strict_types=1);

namespace App\Domain\Customers;

use App\Domain\Reservations\Reservation;
use App\Domain\Shared\HasReference;
use App\Support\ArabicText;
use App\Support\Phone\PhoneNormalizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property string $name
 * @property string|null $notes
 * @property CarbonImmutable|null $archived_at
 * @property-read Collection<int, CustomerPhone> $phones
 * @property-read CustomerPhone|null $primaryPhone
 */
#[Unguarded]
class Customer extends Model
{
    use HasReference;

    protected static function referencePrefix(): string
    {
        return 'CUS';
    }

    /** @return HasMany<CustomerPhone, $this> */
    public function phones(): HasMany
    {
        return $this->hasMany(CustomerPhone::class);
    }

    /** @return HasOne<CustomerPhone, $this> */
    public function primaryPhone(): HasOne
    {
        return $this->hasOne(CustomerPhone::class)->where('is_primary', true);
    }

    /** @return HasMany<CustomerPhoneHistory, $this> */
    public function releasedPhones(): HasMany
    {
        return $this->hasMany(CustomerPhoneHistory::class);
    }

    /** @return HasMany<Reservation, $this> */
    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    /**
     * Finds customers by a phone number in any format, a reference, or a part of the name.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function matching(Builder $query, string $term): void
    {
        $e164 = PhoneNormalizer::normalize($term)->e164;
        $byReference = self::findByReference($term);

        match (true) {
            $e164 !== null => $query->whereRelation('phones', 'phone_e164', $e164),
            $byReference !== null => $query->whereKey($byReference->id),
            default => $query->whereRaw(
                ArabicText::sqlForComparison('customers.name')." LIKE ? ESCAPE '!'",
                ['%'.preg_replace('/[!%_]/', '!$0', ArabicText::normalizeForComparison($term)).'%'],
            ),
        };
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['archived_at' => 'immutable_datetime'];
    }
}
