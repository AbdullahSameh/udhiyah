<?php

declare(strict_types=1);

namespace App\Domain\Shared;

enum Channel: string
{
    case Telegram = 'telegram';
    case Panel = 'panel';
    case System = 'system';
}
