<?php

declare(strict_types=1);

namespace App\Domain\Customers\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class PhoneLimitReached extends UserFacingException
{
    public function errorCode(): string
    {
        return 'phone_limit_reached';
    }
}
