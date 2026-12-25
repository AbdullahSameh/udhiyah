<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use App\Support\Exceptions\UserFacingException;

final class CorrectionTypeMismatch extends UserFacingException
{
    public function errorCode(): string
    {
        return 'correction_type_mismatch';
    }
}
