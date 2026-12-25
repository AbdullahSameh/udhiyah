<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class CannotReverseReversal extends UserFacingException
{
    public function errorCode(): string
    {
        return 'cannot_reverse_reversal';
    }
}
