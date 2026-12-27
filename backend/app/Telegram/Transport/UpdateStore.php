<?php

declare(strict_types=1);

namespace App\Telegram\Transport;

use App\Telegram\Conversation\AccessGate;
use App\Telegram\Group\GroupInbox;
use App\Telegram\Group\GroupMeaning;
use App\Telegram\Jobs\ProcessTelegramChat;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Keeps an update before anything is done with it. Telegram may send one again; it is stored once. */
class UpdateStore
{
    public function __construct(private readonly TelegramClient $telegram, private readonly GroupInbox $group) {}

    /** @param array<string, mixed> $update */
    public function store(array $update): void
    {
        $kind = array_find(TelegramUpdate::KINDS, fn (string $kind) => isset($update[$kind]));
        $body = $kind === null ? [] : $update[$kind];
        $sender = data_get($body, 'from.id');
        $kept = ! is_int($sender) ? null : $this->kept(new TelegramUpdate([
            'kind' => $kind, 'telegram_user_id' => $sender, 'chat_id' => data_get($body, 'chat.id') ?? data_get($body, 'message.chat.id'), 'payload' => self::withoutOtherMessages($update, [$sender, $this->telegram->botId()]),
        ]));

        DB::transaction(function () use ($update, $kind, $body, $sender, $kept): void {
            $isKept = $kept !== null;
            $isNew = TelegramUpdate::query()->insertOrIgnore([
                'bot_id' => $this->telegram->botId(),
                'update_id' => $update['update_id'],
                'kind' => $kind ?? 'other',
                'telegram_user_id' => $isKept ? $sender : null,
                'chat_id' => data_get($body, 'chat.id') ?? data_get($body, 'message.chat.id'),
                'payload' => $isKept ? json_encode($kept, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
                'status' => ($isKept ? UpdateStatus::Received : UpdateStatus::Ignored)->value,
                'received_at' => now(),
            ]) === 1;

            if ($isNew && $isKept) {
                ProcessTelegramChat::dispatch($sender)->afterCommit();
            }
        });
    }

    /**
     * What is stored of an update. In a private chat everything is. In a group most of it is talk, which is never
     * stored (D-42).
     *
     * @return array<string, mixed>|null null: nothing
     */
    private function kept(TelegramUpdate $update): ?array
    {
        $payload = (array) $update->payload;
        if (! AccessGate::isGroup($update)) {
            return $payload;
        }
        try {
            $meaning = $this->group->meaning($update);

            return match (true) {
                $meaning === null => null,
                $meaning->isHint() => [
                    TelegramUpdate::HINT => $meaning === GroupMeaning::SureHint,
                    $update->kind => Arr::only((array) $payload[$update->kind], ['message_id', 'from', 'chat', 'date', 'reply_to_message']),
                ],
                $meaning === GroupMeaning::Photo => [$update->kind => Arr::except((array) $payload[$update->kind], ['caption', 'caption_entities'])],
                default => $payload,
            };
        } catch (Throwable $e) {
            report($e);

            return $payload; // decided again when it is handled: a payment must not get lost here
        }
    }

    /**
     * The text of a message that was replied to, quoted or pressed can be somebody's talk, or a card with a phone number.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<int>  $own  who sent it and the bot: any other author is only marked as such
     * @return array<string, mixed>
     */
    private static function withoutOtherMessages(array $payload, array $own): array
    {
        foreach ([TelegramUpdate::MESSAGE, TelegramUpdate::EDITED] as $kind) {
            if (isset($payload[$kind]['reply_to_message'])) {
                $author = data_get($payload[$kind]['reply_to_message'], 'from.id');
                $isOwn = $author === null || in_array($author, $own, true);
                $payload[$kind]['reply_to_message'] = [...Arr::only($payload[$kind]['reply_to_message'], ['message_id']), ...($isOwn ? [] : [TelegramUpdate::TO_OTHER => true])];
            }
            unset($payload[$kind]['quote'], $payload[$kind]['external_reply']);
        }
        if (isset($payload[TelegramUpdate::PRESS]['message'])) {
            $payload[TelegramUpdate::PRESS]['message'] = Arr::only($payload[TelegramUpdate::PRESS]['message'], ['message_id', 'chat', 'date']);
        }

        return array_filter($payload, fn (mixed $part) => $part !== []);
    }
}
