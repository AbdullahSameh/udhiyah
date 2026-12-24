<?php

declare(strict_types=1);

namespace App\Domain\Shared\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class StaleVersion extends UserFacingException
{
    public function errorCode(): string
    {
        return 'stale_version';
    }
}
