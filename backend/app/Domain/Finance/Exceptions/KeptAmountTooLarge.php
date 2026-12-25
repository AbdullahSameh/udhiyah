<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use App\Support\Exceptions\UserFacingException;
use App\Support\Money;

final class KeptAmountTooLarge extends UserFacingException
{
    public function __construct(private readonly Money $max)
    {
        parent::__construct('kept_amount_too_large');
    }

    public function errorCode(): string
    {
        return 'kept_amount_too_large';
    }

    public function context(): array
    {
        return ['max' => $this->max->format()];
    }
}
