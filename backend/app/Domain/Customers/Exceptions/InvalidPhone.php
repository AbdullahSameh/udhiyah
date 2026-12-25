<?php

declare(strict_types=1);

namespace App\Domain\Customers\Exceptions;

use App\Support\Exceptions\UserFacingException;
use App\Support\Phone\PhoneResult;

final class InvalidPhone extends UserFacingException
{
    private string $input = '';

    private bool $missing = false;

    /** @param string $error one of the PhoneResult errors */
    public static function because(string $error, string $input = ''): self
    {
        $e = new self($error);
        $e->input = $input;
        $e->missing = $error === PhoneResult::EMPTY;

        return $e;
    }

    public function errorCode(): string
    {
        return $this->missing ? 'phone_required' : 'invalid_phone';
    }

    public function context(): array
    {
        return ['value' => $this->input];
    }
}
