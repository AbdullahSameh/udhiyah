<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class OperationKeyReused extends UserFacingException
{
    public function errorCode(): string
    {
        return 'operation_key_reused';
    }
}
