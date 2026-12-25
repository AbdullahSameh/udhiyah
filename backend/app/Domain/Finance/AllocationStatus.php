<?php

declare(strict_types=1);

namespace App\Domain\Finance;

enum AllocationStatus: string
{
    case Active = 'active';
    case Voided = 'voided';
}
