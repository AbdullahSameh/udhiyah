<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class ReceiptAlreadyUsed extends UserFacingException
{
    /** @param list<string> $references of the transactions that have the same file */
    public function __construct(private readonly array $references)
    {
        parent::__construct('receipt_already_used');
    }

    public function errorCode(): string
    {
        return 'receipt_already_used';
    }

    public function context(): array
    {
        return ['references' => implode(', ', $this->references)];
    }
}
