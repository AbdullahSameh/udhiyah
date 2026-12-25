<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Customers\Customer;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmOrder;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Domain\Shared\HasReference;
use App\Models\User;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * Money that moved once. The row never changes: a mistake is reversed and, if needed, replaced.
 *
 * @property int $id
 * @property int $season_id
 * @property TransactionType $type
 * @property Direction $direction
 * @property Money $amount
 * @property string $currency
 * @property int $account_id
 * @property int|null $to_account_id only for a transfer
 * @property PaymentMethod|null $method null only for a transfer
 * @property CarbonImmutable $occurred_on
 * @property int|null $customer_id
 * @property int|null $farm_id
 * @property OutflowCategory|null $outflow_category
 * @property string|null $payee_text
 * @property string|null $paid_by_note who paid, when it wasn't the customer
 * @property string|null $reason
 * @property string|null $external_ref
 * @property string $idempotency_key
 * @property int|null $reverses_tx_id
 * @property int|null $refund_of_tx_id
 * @property int|null $correction_of_tx_id
 * @property int|null $source_draft_id
 * @property int $posted_by_user_id
 * @property CarbonImmutable $posted_at
 * @property-read Season $season
 * @property-read FinancialAccount $account
 * @property-read FinancialAccount|null $toAccount
 * @property-read Customer|null $customer
 * @property-read Farm|null $farm
 * @property-read Collection<int, PaymentAllocation> $allocations
 * @property-read Collection<int, PaymentAllocation> $activeAllocations
 * @property-read Collection<int, Receipt> $receipts
 * @property-read FinancialTransaction|null $reverses
 * @property-read FinancialTransaction|null $reversedBy
 * @property-read FinancialTransaction|null $refundOf
 * @property-read FinancialTransaction|null $correctionOf
 * @property-read FinancialTransaction|null $correctedBy
 * @property-read User $postedBy
 */
#[Unguarded]
class FinancialTransaction extends Model
{
    use HasReference;

    public $timestamps = false;

    protected static function referencePrefix(): string
    {
        return 'TX';
    }

    public function isReversed(): bool
    {
        return $this->relationLoaded('reversedBy') ? $this->reversedBy !== null : $this->reversedBy()->exists();
    }

    /**
     * Those of a customer, farm or account, or with money on a reservation or order now.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function about(Builder $query, Model $record): void
    {
        match (true) {
            $record instanceof Customer => $query->where('customer_id', $record->id),
            $record instanceof Farm => $query->where('farm_id', $record->id),
            $record instanceof FinancialAccount => $query->where(fn (Builder $either) => $either->where('account_id', $record->id)->orWhere('to_account_id', $record->id)),
            $record instanceof Reservation, $record instanceof FarmOrder => $query->whereHas('activeAllocations', fn (Builder $allocations) => $allocations->forTarget($record)),
            default => throw new LogicException('No transactions belong to '.$record::class.'.'),
        };
    }

    /** A mistake in it can be reversed or corrected, once. */
    public function isReversible(): bool
    {
        return $this->type !== TransactionType::Reversal && ! $this->isReversed();
    }

    /** What isn't on any reservation, order or installment now. */
    public function unallocated(): Money
    {
        return $this->activeAllocations->reduce(fn (Money $left, PaymentAllocation $a) => $left->minus($a->amount), $this->amount);
    }

    /** @return BelongsTo<Season, $this> */
    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }

    /** @return BelongsTo<FinancialAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'account_id');
    }

    /** @return BelongsTo<FinancialAccount, $this> */
    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'to_account_id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'transaction_id');
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function activeAllocations(): HasMany
    {
        return $this->allocations()->where('status', AllocationStatus::Active);
    }

    /** @return HasMany<Receipt, $this> */
    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class, 'transaction_id');
    }

    /** @return BelongsTo<FinancialTransaction, $this> */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_tx_id');
    }

    /** @return HasOne<FinancialTransaction, $this> */
    public function reversedBy(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_tx_id');
    }

    /** @return BelongsTo<FinancialTransaction, $this> */
    public function refundOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'refund_of_tx_id');
    }

    /** @return BelongsTo<FinancialTransaction, $this> */
    public function correctionOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'correction_of_tx_id');
    }

    /** @return HasOne<FinancialTransaction, $this> */
    public function correctedBy(): HasOne
    {
        return $this->hasOne(self::class, 'correction_of_tx_id');
    }

    /** @return BelongsTo<User, $this> */
    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by_user_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => TransactionType::class,
            'direction' => Direction::class,
            'amount' => MoneyCast::class,
            'method' => PaymentMethod::class,
            'occurred_on' => 'immutable_date',
            'outflow_category' => OutflowCategory::class,
            'posted_at' => 'immutable_datetime',
        ];
    }
}
