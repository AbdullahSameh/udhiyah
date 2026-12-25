<?php

declare(strict_types=1);

namespace App\Domain\Farms\Exceptions;

use App\Support\Exceptions\UserFacingException;

/** Money was put on it, maybe taken off again: the history still points to it. */
final class InstallmentHasPayments extends UserFacingException
{
    public function errorCode(): string
    {
        return 'installment_has_payments';
    }
}
