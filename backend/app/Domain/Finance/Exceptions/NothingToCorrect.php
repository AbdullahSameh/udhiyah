<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class NothingToCorrect extends UserFacingException
{
    public function errorCode(): string
    {
        return 'nothing_to_correct';
    }
}
