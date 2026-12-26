<?php

declare(strict_types=1);

namespace App\Domain\Users\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class PasswordTooShort extends UserFacingException
{
    public function __construct(private readonly int $min)
    {
        parent::__construct('password_too_short');
    }

    public function errorCode(): string
    {
        return 'password_too_short';
    }

    public function context(): array
    {
        return ['min' => $this->min];
    }
}
