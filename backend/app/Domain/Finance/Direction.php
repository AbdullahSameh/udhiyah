<?php

declare(strict_types=1);

namespace App\Domain\Finance;

/** Whether money comes in, goes out or only moves between our own accounts. */
enum Direction: string
{
    case In = 'in';
    case Out = 'out';
    case Internal = 'internal';

    public function opposite(): self
    {
        return match ($this) {
            self::In => self::Out,
            self::Out => self::In,
            self::Internal => self::Internal,
        };
    }
}
