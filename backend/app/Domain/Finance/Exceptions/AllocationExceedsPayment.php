<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class AllocationExceedsPayment extends UserFacingException
{
    public function errorCode(): string
    {
        return 'allocation_exceeds_payment';
    }
}
