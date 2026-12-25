<?php

declare(strict_types=1);

namespace App\Domain\Farms\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class AgreedCountReached extends UserFacingException
{
    public function errorCode(): string
    {
        return 'agreed_count_reached';
    }
}
