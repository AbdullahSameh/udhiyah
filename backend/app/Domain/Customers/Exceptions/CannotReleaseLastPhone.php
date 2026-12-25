<?php

declare(strict_types=1);

namespace App\Domain\Customers\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class CannotReleaseLastPhone extends UserFacingException
{
    public function errorCode(): string
    {
        return 'cannot_release_last_phone';
    }
}
