<?php

declare(strict_types=1);

namespace App\Domain\Team\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class GroupCodeInvalid extends UserFacingException
{
    public function errorCode(): string
    {
        return 'group_code_invalid';
    }
}
