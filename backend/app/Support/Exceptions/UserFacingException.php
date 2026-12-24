<?php

declare(strict_types=1);

namespace App\Support\Exceptions;

use RuntimeException;

/** An expected refusal that can be shown to the user in their language. */
abstract class UserFacingException extends RuntimeException
{
    /** Key of the message in lang/{ar,en}/domain.php. */
    abstract public function errorCode(): string;

    /** @return array<string, string|int> */
    public function context(): array
    {
        return [];
    }

    public function userMessage(): string
    {
        $message = __('domain.'.$this->errorCode(), $this->context());

        return is_string($message) ? $message : $this->errorCode();
    }
}
