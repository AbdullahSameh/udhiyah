<?php

declare(strict_types=1);

namespace App\Telegram\Jobs;

use App\Telegram\Group\TeamGroupCheck;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxOperation;
use App\Telegram\Transport\OutboxStatus;
use App\Telegram\Transport\SendOptions;
use App\Telegram\Transport\TelegramClient;
use App\Telegram\Transport\TelegramRequestFailed;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sends what is waiting, in order within each chat. */
class SendTelegramOutbox implements ShouldQueue
{
    use Queueable;

    /** Seconds until the next attempt; the last one repeats. */
    private const array BACKOFF = [5, 30, 120, 600, 3600];

    private const int GIVE_UP_AFTER_HOURS = 24;

    /** Nobody else takes a message for this long. If the worker dies meanwhile, it is sent again afterwards. */
    private const int CLAIM_SECONDS = 60;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue('outbox');
    }

    public function handle(TelegramClient $telegram): void
    {
        $waiting = [];
        $lastId = 0;
        while (($message = $this->next($lastId, $waiting)) !== null) {
            $lastId = $message->id;
            if ($message->next_attempt_at->isFuture() || ! $this->claim($message) || ! $this->send($telegram, $message)) {
                $waiting[] = $message->chat_id; // later ones of this chat wait too
            }
        }
    }

    /** @param list<int> $waiting chats */
    private function next(int $afterId, array $waiting): ?OutboxMessage
    {
        return OutboxMessage::query()->sendable()->where('id', '>', $afterId)
            ->whereNotIn('chat_id', $waiting)->orderBy('id')->first();
    }

    private function claim(OutboxMessage $message): bool
    {
        return OutboxMessage::query()->whereKey($message->id)
            ->where('status', OutboxStatus::Pending)->where('next_attempt_at', '<=', now())
            ->update(['next_attempt_at' => now()->addSeconds(self::CLAIM_SECONDS)]) === 1;
    }

    /** False when it has to be tried again later. */
    private function send(TelegramClient $telegram, OutboxMessage $message): bool
    {
        $message->attempts++;
        try {
            $result = $this->call($telegram, $message);
        } catch (TelegramRequestFailed $e) {
            $message->last_error = $e->getMessage();

            $isAboutGroup = ! $e->isTemporary() && $message->chat_id < 0 && app(TeamGroupCheck::class)->failed($e, $message->chat_id);
            if ($e->migratedTo !== null) {
                $message->refresh(); // it has the new id now
                $message->attempts++;
                $message->save();

                return false; // sent by the job that moving it has started
            }

            // Of a group the bot was removed from, it waits until it is back.
            return $e->isTemporary() || $isAboutGroup ? $this->later($message, $e) : $this->end($message, OutboxStatus::Failed);
        }
        $message->telegram_message_id = $result['message_id'] ?? null;
        $message->sent_at = now()->toImmutable();
        $this->follow($message);

        return $this->end($message, OutboxStatus::Sent);
    }

    /** A message that no longer existed was sent again: whatever points to it means the new one from now on. */
    private function follow(OutboxMessage $message): void
    {
        $old = $message->operation === OutboxOperation::Edit ? $message->payload['message_id'] : null;
        if ($old !== null && $message->telegram_message_id !== null && $old !== $message->telegram_message_id) {
            OutboxMessage::query()->where(['chat_id' => $message->chat_id, 'telegram_message_id' => $old])->update(['telegram_message_id' => $message->telegram_message_id]);
        }
    }

    /** @return array<string, mixed> */
    private function call(TelegramClient $telegram, OutboxMessage $message): array
    {
        try {
            $result = $telegram->call($message->operation->method(), $message->payload);
        } catch (TelegramRequestFailed $e) {
            if ($message->operation !== OutboxOperation::Edit || $e->status !== 400) {
                throw $e;
            }
            if (str_contains($e->description, 'message is not modified')) {
                return ['message_id' => $message->payload['message_id']];
            }
            if (preg_match('/message to edit not found|can\'t be edited/', $e->description) !== 1) {
                throw $e;
            }
            $result = $telegram->call(OutboxOperation::Send->method(), [
                ...array_diff_key($message->payload, ['message_id' => true]),
                ...($message->chat_id < 0 ? new SendOptions(protected: true)->toParams() : []), // a group (A-48)
            ]);
        }

        return is_array($result) ? $result : [];
    }

    private function later(OutboxMessage $message, TelegramRequestFailed $e): bool
    {
        if ($message->created_at->addHours(self::GIVE_UP_AFTER_HOURS)->lessThanOrEqualTo(now())) {
            return $this->end($message, OutboxStatus::Failed);
        }
        $seconds = $e->retryAfter ?? self::BACKOFF[min($message->attempts, count(self::BACKOFF)) - 1];
        $message->next_attempt_at = now()->addSeconds($seconds)->toImmutable();
        $message->save();
        self::dispatch()->delay($seconds);

        return false;
    }

    private function end(OutboxMessage $message, OutboxStatus $status): bool
    {
        $message->status = $status;
        $message->save();

        return true;
    }
}
