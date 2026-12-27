<?php

declare(strict_types=1);

namespace App\Domain\Users\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class PasswordTooObvious extends UserFacingException
{
    public function __construct()
    {
        parent::__construct('password_too_obvious');
    }

    public function errorCode(): string
    {
        return 'password_too_obvious';
    }
}
