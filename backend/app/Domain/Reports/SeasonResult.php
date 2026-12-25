<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Support\Money;

/** The lines of a season's result. They are never added up to one "profit" (D-21). */
final readonly class SeasonResult
{
    /** @param list<CowTrade> $cows by id */
    public function __construct(
        public array $cows,
        /** Charged, not collected, on reservations whose total is final (A-11). */
        public Money $feesCharged,
        /** The fee for places nobody booked, in groups that have a cow (D-15). */
        public Money $unallocatedFee,
        public Money $butcherPaid,
        public Money $otherOutflows,
        public Money $cowRounding,
        public Money $feeRounding,
        /** Kept from cancelled reservations (D-27). */
        public Money $keptAmounts,
        public FarmAccountsReport $farms,
        /** Reservations whose amount isn't known yet, so none of the lines above has it. */
        public int $reservationsNotFinal,
    ) {}

    /** Gross trading margin: selling value less purchase value of the fully booked cows. */
    public function margin(): Money
    {
        return Money::sum($this->marginByFarm());
    }

    /** @return array<int, Money> by farm id, only farms with a cow that has a margin */
    public function marginByFarm(): array
    {
        $margins = [];
        foreach ($this->cows as $trade) {
            if ($trade->margin !== null) {
                $margins[$trade->cow->farm_id] = ($margins[$trade->cow->farm_id] ?? Money::zero())->plus($trade->margin);
            }
        }

        return $margins;
    }

    public function slaughteringDifference(): Money
    {
        return $this->feesCharged->minus($this->butcherPaid);
    }
}
