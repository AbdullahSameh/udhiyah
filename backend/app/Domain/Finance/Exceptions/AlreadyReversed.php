<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class AlreadyReversed extends UserFacingException
{
    public function errorCode(): string
    {
        return 'already_reversed';
    }
}
