<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Exceptions;

use App\Support\Exceptions\UserFacingException;

/** It was saved or cancelled already. */
final class DraftNotOpen extends UserFacingException
{
    public function errorCode(): string
    {
        return 'draft_not_open';
    }
}
