<?php

declare(strict_types=1);

namespace App\Domain\Users\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class LinkCodeInvalid extends UserFacingException
{
    public function errorCode(): string
    {
        return 'link_code_invalid';
    }
}
