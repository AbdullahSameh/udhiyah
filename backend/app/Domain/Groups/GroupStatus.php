<?php

declare(strict_types=1);

namespace App\Domain\Groups;

enum GroupStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}
