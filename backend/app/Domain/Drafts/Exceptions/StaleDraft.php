<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Exceptions;

use App\Support\Exceptions\UserFacingException;

/** The draft, or what its card was based on, changed after the card was shown. */
final class StaleDraft extends UserFacingException
{
    public function errorCode(): string
    {
        return 'stale_draft';
    }
}
