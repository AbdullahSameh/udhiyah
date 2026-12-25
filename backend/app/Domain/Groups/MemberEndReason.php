<?php

declare(strict_types=1);

namespace App\Domain\Groups;

enum MemberEndReason: string
{
    case Released = 'released';
    case Moved = 'moved';
    case ShareChanged = 'share_changed';
    case Cancelled = 'cancelled';
}
