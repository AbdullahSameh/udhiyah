<?php

declare(strict_types=1);

namespace App\Domain\Groups\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class GroupHasNoCow extends UserFacingException
{
    public function errorCode(): string
    {
        return 'group_has_no_cow';
    }
}
