<?php

declare(strict_types=1);

namespace App\Domain\Shared\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class ReasonRequired extends UserFacingException
{
    public function errorCode(): string
    {
        return 'reason_required';
    }
}
