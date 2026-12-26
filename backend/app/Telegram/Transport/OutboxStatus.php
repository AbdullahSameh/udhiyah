<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

enum OutboxStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Failed = 'failed';
}
