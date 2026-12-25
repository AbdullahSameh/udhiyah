<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class AllocationsFixed extends UserFacingException
{
    public function errorCode(): string
    {
        return 'allocations_fixed';
    }
}
