<?php

declare(strict_types=1);

namespace App\Domain\Groups;

use App\Support\ShareFraction;

enum GroupFill: string
{
    case Empty = 'empty';
    case Partial = 'partial';
    /** The whole cow is booked, or there are 7 participants. */
    case Full = 'full';

    public static function of(int $participants, int $units): self
    {
        return match (true) {
            $participants === 0 => self::Empty,
            $units === ShareFraction::TOTAL_UNITS, $participants === GroupAllocationService::MAX_PARTICIPANTS => self::Full,
            default => self::Partial,
        };
    }
}
