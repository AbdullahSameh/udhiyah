<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class InvalidAnswer extends UserFacingException
{
    public function errorCode(): string
    {
        return 'invalid_answer';
    }
}
