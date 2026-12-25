<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Domain\Farms\Farm;
use App\Domain\Seasons\Season;

/** Money to a farm. What isn't allocated is shown beside the farm's orders until it is. */
final readonly class FarmPaymentData implements PostingData
{
    /** @param list<AllocationLine> $allocations orders or installments of this farm */
    public function __construct(
        public Season $season,
        public Farm $farm,
        public Movement $movement,
        public array $allocations = [],
    ) {}

    public function columns(): array
    {
        return [
            'season_id' => $this->season->id,
            'type' => TransactionType::FarmPayment,
            'direction' => Direction::Out,
            'farm_id' => $this->farm->id,
            ...$this->movement->columns(),
        ];
    }

    public function lines(): array
    {
        return $this->allocations;
    }
}
