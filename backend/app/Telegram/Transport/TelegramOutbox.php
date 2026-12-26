<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

use App\Telegram\Jobs\SendTelegramOutbox;
use App\Telegram\Screens\Message;
use Illuminate\Support\Facades\DB;

/** Notes down what the bot has to say, inside the transaction that did the work. A worker sends it after the commit. */
final class TelegramOutbox
{
    private const int MAX_NOTICE = 200;

    public function send(int $chatId, Message $message, string $key): void
    {
        $this->add($chatId, OutboxOperation::Send, ['chat_id' => $chatId, ...$message->toParams()], $key);
    }

    public function edit(int $chatId, int $messageId, Message $message, string $key): void
    {
        $this->add($chatId, OutboxOperation::Edit, ['chat_id' => $chatId, 'message_id' => $messageId, ...$message->toParams()], $key);
    }

    public function answer(int $chatId, string $callbackId, ?string $notice, string $key): void
    {
        $this->add($chatId, OutboxOperation::Answer, [
            'callback_query_id' => $callbackId,
            ...($notice === null ? [] : ['text' => mb_substr($notice, 0, self::MAX_NOTICE)]),
        ], $key);
    }

    /** @param array<string, mixed> $payload */
    private function add(int $chatId, OutboxOperation $operation, array $payload, string $key): void
    {
        DB::transaction(function () use ($chatId, $operation, $payload, $key): void {
            OutboxMessage::query()->insertOrIgnore([
                'chat_id' => $chatId,
                'operation' => $operation->value,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'dedupe_key' => $key,
                'next_attempt_at' => now(),
                'created_at' => now(),
            ]);
            SendTelegramOutbox::dispatch()->afterCommit();
        });
    }
}
