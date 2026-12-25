<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmOrderCounts;

/** The cows of one farm over all its orders in a season. */
final readonly class FarmCows
{
    public function __construct(public Farm $farm, public FarmOrderCounts $counts) {}
}
