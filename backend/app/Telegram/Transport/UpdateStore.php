<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

use App\Telegram\Jobs\ProcessTelegramChat;
use Illuminate\Support\Facades\DB;

/** Keeps an update before anything is done with it. Telegram may send one again; it is stored once. */
class UpdateStore
{
    /** @param array<string, mixed> $update */
    public function store(array $update): void
    {
        $kind = array_find(TelegramUpdate::KINDS, fn (string $kind) => isset($update[$kind]));
        $body = $kind === null ? [] : $update[$kind];
        $sender = data_get($body, 'from.id');
        $usable = is_int($sender);

        DB::transaction(function () use ($update, $kind, $body, $sender, $usable): void {
            $isNew = TelegramUpdate::query()->insertOrIgnore([
                'bot_id' => app(TelegramClient::class)->botId(),
                'update_id' => $update['update_id'],
                'kind' => $kind ?? 'other',
                'telegram_user_id' => $usable ? $sender : null,
                'chat_id' => data_get($body, 'chat.id') ?? data_get($body, 'message.chat.id'),
                'payload' => $usable ? json_encode($update, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
                'status' => ($usable ? UpdateStatus::Received : UpdateStatus::Ignored)->value,
                'received_at' => now(),
            ]) === 1;

            if ($isNew && $usable) {
                ProcessTelegramChat::dispatch($sender)->afterCommit();
            }
        });
    }
}
