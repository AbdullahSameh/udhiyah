<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Reservations\Reservation;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * The part of a transaction that belongs to one reservation, farm order or installment. It can only be voided.
 *
 * @property int $id
 * @property int $transaction_id
 * @property int $season_id
 * @property int|null $reservation_id
 * @property int|null $farm_order_id
 * @property int|null $farm_installment_id
 * @property Money $amount
 * @property AllocationStatus $status
 * @property CarbonImmutable|null $voided_at
 * @property int|null $voided_by_user_id
 * @property string|null $void_reason
 * @property int $created_by_user_id
 * @property CarbonImmutable $created_at
 * @property-read FinancialTransaction $transaction
 * @property-read Reservation|null $reservation
 * @property-read FarmOrder|null $farmOrder
 * @property-read FarmInstallment|null $installment
 */
#[Unguarded]
class PaymentAllocation extends Model
{
    public $timestamps = false;

    /**
     * On a reservation, or on an order or one of its installments.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function forTarget(Builder $query, Reservation|FarmOrder $target): void
    {
        $target instanceof Reservation
            ? $query->where('reservation_id', $target->id)
            : $query->where(fn (Builder $either) => $either->where('farm_order_id', $target->id)
                ->orWhereIn('farm_installment_id', FarmInstallment::query()->select('id')->where('farm_order_id', $target->id)));
    }

    public function isActive(): bool
    {
        return $this->status === AllocationStatus::Active;
    }

    /** The database allows exactly one of the three. */
    public function target(): Reservation|FarmOrder|FarmInstallment
    {
        return $this->reservation ?? $this->farmOrder ?? $this->installment ?? throw new LogicException("Allocation {$this->id} has no target.");
    }

    /** @return BelongsTo<FinancialTransaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(FinancialTransaction::class, 'transaction_id');
    }

    /** @return BelongsTo<Reservation, $this> */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /** @return BelongsTo<FarmOrder, $this> */
    public function farmOrder(): BelongsTo
    {
        return $this->belongsTo(FarmOrder::class);
    }

    /** @return BelongsTo<FarmInstallment, $this> */
    public function installment(): BelongsTo
    {
        return $this->belongsTo(FarmInstallment::class, 'farm_installment_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class,
            'status' => AllocationStatus::class,
            'voided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
