<?php

declare(strict_types=1);

namespace App\Domain\Users\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class CannotDeactivate extends UserFacingException
{
    public function errorCode(): string
    {
        return 'cannot_deactivate_yourself';
    }
}
