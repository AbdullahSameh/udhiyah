<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use App\Support\Exceptions\UserFacingException;
use Carbon\CarbonImmutable;

final class InvalidTransactionDate extends UserFacingException
{
    public function __construct(private readonly CarbonImmutable $from)
    {
        parent::__construct('invalid_transaction_date');
    }

    public function errorCode(): string
    {
        return 'invalid_transaction_date';
    }

    public function context(): array
    {
        return ['from' => $this->from->toDateString()];
    }
}
