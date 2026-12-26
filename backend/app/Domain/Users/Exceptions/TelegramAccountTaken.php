<?php

declare(strict_types=1);

namespace App\Domain\Users\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class TelegramAccountTaken extends UserFacingException
{
    public function errorCode(): string
    {
        return 'telegram_account_taken';
    }
}
