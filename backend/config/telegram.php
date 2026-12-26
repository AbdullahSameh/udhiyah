<?php

declare(strict_types=1);

return [
    // From @BotFather. It belongs in .env only and is never logged.
    'token' => env('TELEGRAM_BOT_TOKEN', ''),
    'username' => env('TELEGRAM_BOT_USERNAME', ''),

    // Both must be long random texts. While one is empty the webhook refuses everything.
    'webhook_path' => env('TELEGRAM_WEBHOOK_PATH', ''),
    'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET', ''),
];
