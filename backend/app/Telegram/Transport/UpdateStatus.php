<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

enum UpdateStatus: string
{
    case Received = 'received';
    case Processed = 'processed';
    /** Nothing the bot answers to, or from someone it doesn't know. */
    case Ignored = 'ignored';
    case Failed = 'failed';
}
