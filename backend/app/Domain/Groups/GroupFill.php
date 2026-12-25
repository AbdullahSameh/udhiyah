<?php

declare(strict_types=1);

namespace App\Domain\Groups;

enum GroupFill: string
{
    case Empty = 'empty';
    case Partial = 'partial';
    /** The whole cow is booked, or there are 7 participants. */
    case Full = 'full';
}
