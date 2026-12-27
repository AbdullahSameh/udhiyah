<?php

declare(strict_types=1);

return [
    // From @BotFather. It belongs in .env only and is never logged.
    'token' => env('TELEGRAM_BOT_TOKEN', ''),
    // Kept without the @ that Telegram shows before it: links and commands add their own.
    'username' => ltrim(trim((string) env('TELEGRAM_BOT_USERNAME', '')), '@'),

    // Both must be long random texts. While one is empty the webhook refuses everything.
    'webhook_path' => env('TELEGRAM_WEBHOOK_PATH', ''),
    'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET', ''),
];
