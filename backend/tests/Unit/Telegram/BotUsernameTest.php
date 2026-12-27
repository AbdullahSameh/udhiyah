<?php

declare(strict_types=1);

it('takes the username of the bot with or without the @ that Telegram shows', function (string $written) {
    $before = $_SERVER['TELEGRAM_BOT_USERNAME'] ?? null;
    $_SERVER['TELEGRAM_BOT_USERNAME'] = $written;
    try {
        $config = require __DIR__.'/../../../config/telegram.php';
    } finally {
        if ($before === null) {
            unset($_SERVER['TELEGRAM_BOT_USERNAME']);
        } else {
            $_SERVER['TELEGRAM_BOT_USERNAME'] = $before;
        }
    }

    expect($config['username'])->toBe('some_bot');
})->with(['some_bot', '@some_bot', ' @some_bot ']);
