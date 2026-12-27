<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Telegram\Transport\TelegramRequestFailed;
use App\Telegram\Transport\Webhook;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('telegram:webhook {action : set, info or remove}')]
#[Description('Connect the bot to this server, show the connection or remove it. Messages that wait are kept.')]
class TelegramWebhook extends Command
{
    public function handle(Webhook $webhook): int
    {
        if (config()->string('telegram.token') === '') {
            $this->error('TELEGRAM_BOT_TOKEN is empty.');

            return self::FAILURE;
        }

        try {
            return match ($this->argument('action')) {
                'set' => $this->set($webhook),
                'info' => $this->showState($webhook),
                'remove' => $this->remove($webhook),
                default => $this->fails('Use set, info or remove.'),
            };
        } catch (TelegramRequestFailed $e) {
            return $this->fails($e->getMessage());
        }
    }

    private function set(Webhook $webhook): int
    {
        if (! Webhook::hasHttps()) {
            return $this->fails('APP_URL must start with https://.');
        }
        if (! Webhook::hasLongSecrets()) {
            return $this->fails('TELEGRAM_WEBHOOK_PATH and TELEGRAM_WEBHOOK_SECRET need 32 to 256 letters, digits, - or _.');
        }
        $webhook->set();
        $this->info('The bot is connected to this server.');

        return self::SUCCESS;
    }

    private function showState(Webhook $webhook): int
    {
        $state = $webhook->state();
        $this->line(match (true) {
            $state->isOurs => 'The bot is connected to this server.',
            $state->isSet => 'The bot is connected to another address.',
            default => 'The bot is not connected.',
        });
        $this->line("Messages waiting at Telegram: {$state->waiting}");
        if ($state->lastErrorAt !== null) {
            $this->line("Last error: {$state->lastErrorAt->toIso8601String()} {$state->lastError}");
        }

        return self::SUCCESS;
    }

    private function remove(Webhook $webhook): int
    {
        $webhook->remove();
        $this->info('The bot is disconnected. Telegram keeps new messages for 24 hours.');

        return self::SUCCESS;
    }

    private function fails(string $why): int
    {
        $this->error($why);

        return self::FAILURE;
    }
}
