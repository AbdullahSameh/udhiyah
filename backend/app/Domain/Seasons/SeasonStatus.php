<?php

declare(strict_types=1);

namespace App\Domain\Seasons;

enum SeasonStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}
