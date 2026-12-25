<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use App\Domain\Shared\Exceptions\ReasonRequired;
use App\Support\Text;

/** The reason a user gives for a change. */
final class Reason
{
    public static function required(?string $reason): string
    {
        return self::optional($reason) ?? throw new ReasonRequired;
    }

    public static function optional(?string $reason): ?string
    {
        return Text::optional($reason, 'reason', Text::MAX_NOTES);
    }
}
