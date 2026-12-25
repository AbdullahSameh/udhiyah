<?php

declare(strict_types=1);

namespace App\Domain\Seasons\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class SeasonYearTaken extends UserFacingException
{
    public function errorCode(): string
    {
        return 'season_year_taken';
    }
}
