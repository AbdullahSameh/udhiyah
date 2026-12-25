<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class AccountNameTaken extends UserFacingException
{
    public function errorCode(): string
    {
        return 'account_name_taken';
    }
}
