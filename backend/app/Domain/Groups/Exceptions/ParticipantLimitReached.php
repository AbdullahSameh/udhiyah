<?php

declare(strict_types=1);

namespace App\Domain\Groups\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class ParticipantLimitReached extends UserFacingException
{
    public function errorCode(): string
    {
        return 'participant_limit_reached';
    }
}
