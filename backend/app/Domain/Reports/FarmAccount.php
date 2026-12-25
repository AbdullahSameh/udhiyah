<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Farms\Farm;
use App\Domain\Finance\FarmSummary;

final readonly class FarmAccount
{
    public function __construct(public Farm $farm, public FarmSummary $summary) {}
}
