<?php

declare(strict_types=1);

namespace App\Domain\Groups\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class GroupAlreadyHasCow extends UserFacingException
{
    public function errorCode(): string
    {
        return 'group_already_has_cow';
    }
}
