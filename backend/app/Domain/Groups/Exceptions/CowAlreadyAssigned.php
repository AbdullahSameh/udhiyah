<?php

declare(strict_types=1);

namespace App\Domain\Groups\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class CowAlreadyAssigned extends UserFacingException
{
    public function errorCode(): string
    {
        return 'cow_already_assigned';
    }
}
