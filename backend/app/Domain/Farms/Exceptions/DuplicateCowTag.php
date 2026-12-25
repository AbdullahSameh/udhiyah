<?php

declare(strict_types=1);

namespace App\Domain\Farms\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class DuplicateCowTag extends UserFacingException
{
    public function errorCode(): string
    {
        return 'duplicate_cow_tag';
    }
}
