<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Telegram\Transport\TelegramClient;
use App\Telegram\Transport\TelegramRequestFailed;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;

#[Signature('telegram:poll {--times= : Ask this many times, then stop}')]
#[Description('Development only: fetch messages from Telegram without a public address. Stop it with Ctrl+C.')]
class TelegramPoll extends Command
{
    private const int WAIT_SECONDS = 25;

    private const array COMMANDS = ['menu' => 'Menu', 'pending' => 'Unfinished operations', 'reports' => 'Reports', 'language' => 'Language', 'cancel' => 'Stop answering the question'];

    public function handle(TelegramClient $telegram, UpdateStore $updates): int
    {
        if (app()->isProduction()) {
            $this->error('The live bot uses the webhook.');

            return self::FAILURE;
        }
        if (config()->string('telegram.token') === '') {
            $this->error('Set TELEGRAM_BOT_TOKEN in backend/.env first.');

            return self::FAILURE;
        }

        $times = $this->option('times') === null ? null : (int) $this->option('times');
        $next = null;
        $isReady = false;
        while ($times === null || $times-- > 0) {
            try {
                if (! $isReady) {
                    $telegram->call('deleteWebhook');
                    $this->setCommands($telegram);
                    $isReady = true;
                    $this->info('Waiting for messages.');
                }
                $batch = $telegram->call('getUpdates', [
                    'timeout' => self::WAIT_SECONDS,
                    'allowed_updates' => TelegramUpdate::KINDS,
                    ...($next === null ? [] : ['offset' => $next]),
                ], self::WAIT_SECONDS + 10);
            } catch (TelegramRequestFailed $e) {
                if ($e->status === 409) {
                    $this->error("Another program is already reading this bot's messages.");

                    return self::FAILURE;
                }
                if (! $e->isTemporary()) {
                    $this->error($e->getMessage());

                    return self::FAILURE;
                }
                $this->warn("{$e->getMessage()}. Trying again.");
                Sleep::for($e->retryAfter ?? 3)->seconds();

                continue;
            }

            foreach ($batch as $update) {
                $updates->store($update);
                // Sent with the next request: until then Telegram keeps what wasn't stored.
                $next = $update['update_id'] + 1;
            }
        }

        return self::SUCCESS;
    }

    /** The list that Telegram shows beside the text field, in both languages. */
    private function setCommands(TelegramClient $telegram): void
    {
        foreach (['ar', 'en'] as $locale) {
            $telegram->call('setMyCommands', [
                ...($locale === 'en' ? ['language_code' => 'en'] : []),
                'commands' => array_map(fn (string $name, string $text) => ['command' => $name, 'description' => __($text, locale: $locale)], array_keys(self::COMMANDS), self::COMMANDS),
            ]);
        }
    }
}
