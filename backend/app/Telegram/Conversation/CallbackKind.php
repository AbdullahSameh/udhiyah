<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

enum CallbackKind: string
{
    case Draft = 'd';
    case Screen = 's';
    case Start = 'n';
    case Language = 'l';
}
