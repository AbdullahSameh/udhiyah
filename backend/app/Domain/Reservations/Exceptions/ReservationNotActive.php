<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class ReservationNotActive extends UserFacingException
{
    public function errorCode(): string
    {
        return 'reservation_not_active';
    }
}
