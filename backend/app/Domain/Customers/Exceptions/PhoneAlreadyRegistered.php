<?php

declare(strict_types=1);

namespace App\Domain\Customers\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class PhoneAlreadyRegistered extends UserFacingException
{
    /** Both are null when two people claimed the number at the same moment and the database refused one. */
    public function __construct(
        public readonly ?string $e164 = null,
        public readonly ?int $existingCustomerId = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct('phone_already_registered', previous: $previous);
    }

    public function errorCode(): string
    {
        return 'phone_already_registered';
    }
}
