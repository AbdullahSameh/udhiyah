<?php

declare(strict_types=1);

namespace App\Domain\Team;

enum TeamGroupStatus: string
{
    case Unlinked = 'unlinked';
    case Active = 'active';
    /** Somebody who isn't a user is in it. */
    case Paused = 'paused';
    /** The bot was removed, or the group no longer exists. */
    case Unreachable = 'unreachable';
}
