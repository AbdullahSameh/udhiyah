<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Customers\Customer;
use App\Domain\Reservations\Reservation;
use App\Domain\Seasons\Season;
use App\Domain\Shared\Reason;

/** Money given back: either what was paid for one reservation, or a customer's unallocated credit. */
final readonly class RefundData implements PostingData
{
    private function __construct(
        public int $seasonId,
        public int $customerId,
        public ?Reservation $reservation,
        public Movement $movement,
        public string $reason,
        public ?FinancialTransaction $refundOf,
    ) {}

    /** It is recorded for the reservation's customer, even if someone else paid (A-22). */
    public static function forReservation(Reservation $reservation, Movement $movement, string $reason, ?FinancialTransaction $refundOf = null): self
    {
        return new self($reservation->season_id, $reservation->customer_id, $reservation, $movement, $reason, $refundOf);
    }

    public static function forCredit(Season $season, Customer $customer, Movement $movement, string $reason, ?FinancialTransaction $refundOf = null): self
    {
        return new self($season->id, $customer->id, null, $movement, $reason, $refundOf);
    }

    public function columns(): array
    {
        return [
            'season_id' => $this->seasonId,
            'type' => TransactionType::CustomerRefund,
            'direction' => Direction::Out,
            'customer_id' => $this->customerId,
            'reason' => Reason::required($this->reason),
            ...($this->refundOf === null ? [] : ['refund_of_tx_id' => $this->refundOf->id]),
            ...$this->movement->columns(),
        ];
    }

    public function lines(): array
    {
        return $this->reservation === null ? [] : [new AllocationLine($this->reservation, $this->movement->amount)];
    }
}
