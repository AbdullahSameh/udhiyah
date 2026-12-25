<?php

declare(strict_types=1);

namespace App\Domain\Reports;

enum CowTradeKind: string
{
    /** The whole cow is booked. Only these cows have a margin (D-21). */
    case FullyBooked = 'fully_booked';
    case PartlyBooked = 'partly_booked';
    case NoGroup = 'no_group';
}
