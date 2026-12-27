<?php

declare(strict_types=1);

namespace App\Monitoring;

enum AlertKind: string
{
    case Workers = 'workers';
    case Telegram = 'telegram';
    case Webhook = 'webhook';
    case FailedUpdates = 'failed_updates';
    case FailedMessages = 'failed_messages';
    case Errors = 'errors';
    case Disk = 'disk';
    case Finance = 'finance';
}
