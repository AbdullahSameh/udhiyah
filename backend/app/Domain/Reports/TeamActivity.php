<?php

declare(strict_types=1);

namespace App\Domain\Reports;

/** What was recorded in a period, whatever date it was given. */
final readonly class TeamActivity
{
    /**
     * @param  int  $corrections  corrected or reversed transactions
     * @param  int  $backDated  operations with money of an earlier day than the one they were recorded on
     * @param  array<int, int>  $operationsByUser  user id => how many
     */
    public function __construct(
        public CashFlow $cashFlow,
        public int $reservations,
        public int $cancelledReservations,
        public int $corrections,
        public int $backDated,
        public array $operationsByUser,
    ) {}

    public function operations(): int
    {
        return array_sum($this->operationsByUser);
    }
}
