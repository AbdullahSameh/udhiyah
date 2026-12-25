<?php

declare(strict_types=1);

namespace App\Domain\Farms\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class CowRemoved extends UserFacingException
{
    public function errorCode(): string
    {
        return 'cow_removed';
    }
}
