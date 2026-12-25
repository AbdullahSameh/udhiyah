<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class InvalidAllocationTarget extends UserFacingException
{
    public function errorCode(): string
    {
        return 'invalid_allocation_target';
    }
}
