<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

enum ReservationStatus: string
{
    case Active = 'active';
    case Cancelled = 'cancelled';
}
