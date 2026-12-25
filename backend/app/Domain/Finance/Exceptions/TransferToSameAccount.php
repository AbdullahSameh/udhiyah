<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class TransferToSameAccount extends UserFacingException
{
    public function errorCode(): string
    {
        return 'transfer_to_same_account';
    }
}
