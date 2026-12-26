<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Exceptions;

use App\Support\Exceptions\UserFacingException;

/** Someone else registered the number under another name after the card was shown. */
final class CustomerNowRegistered extends UserFacingException
{
    public function errorCode(): string
    {
        return 'customer_now_registered';
    }
}
