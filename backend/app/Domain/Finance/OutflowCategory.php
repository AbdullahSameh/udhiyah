<?php

declare(strict_types=1);

namespace App\Domain\Finance;

/** What an expense that isn't a farm payment is for (D-20). */
enum OutflowCategory: string
{
    case Slaughtering = 'slaughtering';
    case Other = 'other';
}
