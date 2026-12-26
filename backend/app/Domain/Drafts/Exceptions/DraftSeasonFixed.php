<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class DraftSeasonFixed extends UserFacingException
{
    public function errorCode(): string
    {
        return 'draft_season_fixed';
    }
}
