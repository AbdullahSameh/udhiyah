<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class ReservationNotCancelled extends UserFacingException
{
    public function errorCode(): string
    {
        return 'reservation_not_cancelled';
    }
}
