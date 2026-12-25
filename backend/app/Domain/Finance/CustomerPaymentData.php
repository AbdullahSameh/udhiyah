<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Customers\Customer;
use App\Domain\Seasons\Season;
use App\Support\Text;

/** Money from a customer. What isn't allocated stays as their credit in this season (A-20). */
final readonly class CustomerPaymentData implements PostingData
{
    public const int MAX_PAID_BY = 150;

    /** @param list<AllocationLine> $allocations reservations, also of other customers (AC-18) */
    public function __construct(
        public Season $season,
        public Customer $payer,
        public Movement $movement,
        public array $allocations = [],
        public ?string $paidByNote = null,
    ) {}

    public function columns(): array
    {
        return [
            'season_id' => $this->season->id,
            'type' => TransactionType::CustomerPayment,
            'direction' => Direction::In,
            'customer_id' => $this->payer->id,
            'paid_by_note' => Text::optional($this->paidByNote, 'paid_by_note', self::MAX_PAID_BY),
            ...$this->movement->columns(),
        ];
    }

    public function lines(): array
    {
        return $this->allocations;
    }
}
