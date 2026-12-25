<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Pricing\ReservationCharge;
use App\Domain\Reservations\Reservation;
use App\Support\Money;

/** What a customer owes for one reservation and what was paid for it. Nothing here is stored (D-08). */
final readonly class ReservationBalance
{
    public function __construct(
        public Reservation $reservation,
        public ReservationCharge $charge,
        public Money $netPaid,
        /** What the business keeps of a cancelled reservation's money (D-27). */
        public Money $kept,
    ) {}

    /** Positive while the customer owes, negative when they paid more. Null until the charge is final. */
    public function balance(): ?Money
    {
        return $this->charge->total()->amount?->plus($this->kept)->minus($this->netPaid);
    }

    public function remaining(): ?Money
    {
        return $this->balance()?->positivePart();
    }

    /** What someone most likely wants to give back or move: what was paid too much, or else all there is. */
    public function movable(): Money
    {
        return $this->overpaid()?->isZero() === false ? $this->overpaid() : $this->netPaid->minus($this->kept)->positivePart();
    }

    /** For a cancelled reservation: what is left to refund or move. */
    public function overpaid(): ?Money
    {
        return $this->balance()?->negated()->positivePart();
    }
}
