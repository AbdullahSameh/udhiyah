<?php

declare(strict_types=1);

namespace App\Domain\Groups\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class GroupClosed extends UserFacingException
{
    public function errorCode(): string
    {
        return 'group_closed';
    }
}
