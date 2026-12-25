<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Farms\FarmInstallment;
use App\Domain\Farms\FarmOrder;
use App\Domain\Reservations\Reservation;
use App\Support\Money;

/** A part of a payment and what it is for. */
final readonly class AllocationLine
{
    public function __construct(public Reservation|FarmOrder|FarmInstallment $target, public Money $amount) {}

    /** The column of payment_allocations that points to this target. */
    public function column(): string
    {
        return match (true) {
            $this->target instanceof Reservation => 'reservation_id',
            $this->target instanceof FarmOrder => 'farm_order_id',
            $this->target instanceof FarmInstallment => 'farm_installment_id',
        };
    }
}
