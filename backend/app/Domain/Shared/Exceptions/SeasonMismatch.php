<?php

declare(strict_types=1);

namespace App\Domain\Shared\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class SeasonMismatch extends UserFacingException
{
    public function errorCode(): string
    {
        return 'season_mismatch';
    }
}
