<?php

declare(strict_types=1);

namespace App\Domain\Customers;

enum ResolutionStatus
{
    /** Every known number belongs to one customer. */
    case Matched;
    /** At least one valid number and none is registered. */
    case NewCustomer;
    /** The numbers belong to different customers: a person must choose. */
    case Conflict;
    /** No valid number. A name alone never identifies anyone. */
    case NeedsPhone;
}
