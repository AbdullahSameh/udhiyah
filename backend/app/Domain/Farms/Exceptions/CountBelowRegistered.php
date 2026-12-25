<?php

declare(strict_types=1);

namespace App\Domain\Farms\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class CountBelowRegistered extends UserFacingException
{
    public function errorCode(): string
    {
        return 'count_below_registered';
    }
}
