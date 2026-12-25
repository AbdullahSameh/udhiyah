<?php

declare(strict_types=1);

namespace App\Domain\Groups\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class ReservationAlreadyGrouped extends UserFacingException
{
    public function errorCode(): string
    {
        return 'reservation_already_grouped';
    }
}
