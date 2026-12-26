<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

enum OutboxOperation: string
{
    case Send = 'send';
    case Edit = 'edit';
    /** Ends the waiting sign on a pressed button, with or without a short notice. */
    case Answer = 'answer';

    public function method(): string
    {
        return match ($this) {
            self::Send => 'sendMessage',
            self::Edit => 'editMessageText',
            self::Answer => 'answerCallbackQuery',
        };
    }
}
