<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Models\User;
use App\Telegram\Group\GroupHandler;
use App\Telegram\Screens\Message;
use App\Telegram\Screens\ScreenCode;
use App\Telegram\Screens\ScreenRegistry;
use App\Telegram\Transport\TelegramClient;
use App\Telegram\Transport\TelegramOutbox;
use App\Telegram\Transport\TelegramRequestFailed;
use App\Telegram\Transport\TelegramUpdate;
use Illuminate\Support\Traits\Localizable;

/** Decides what an update means. */
class UpdateHandler
{
    use Localizable;

    public function __construct(
        private readonly AccessGate $gate,
        private readonly Reception $reception,
        private readonly Conversation $conversation,
        private readonly ScreenRegistry $screens,
        private readonly TelegramOutbox $outbox,
        private readonly TelegramClient $telegram,
        private readonly GroupHandler $group,
    ) {}

    /** Runs inside the transaction that also marks the update as processed: no HTTP here. */
    public function handle(TelegramUpdate $update, ?string $file = null): void
    {
        if (AccessGate::isGroup($update)) {
            $this->group->handle($update, $file);

            return;
        }
        $user = $this->gate->check($update);
        // The worker stays alive: the language of one user must not remain for the next.
        if ($user !== null) {
            $this->withLocale($user->locale, fn () => $this->answer($update, $user, $file));

            return;
        }
        $this->withLocale('ar', function () use ($update): void {
            $linked = $this->reception->receive($update);
            if ($linked !== null) {
                $this->withLocale($linked->locale, fn () => $this->greet($update, $linked));
            }
        });
    }

    /** Runs before the transaction. Returns the path of a downloaded file. */
    public function prepare(TelegramUpdate $update): ?string
    {
        $isForUs = AccessGate::isGroup($update) || $this->gate->check($update) !== null;
        $fileId = match (true) {
            ! $isForUs => null,
            AccessGate::isGroup($update) => $this->group->fileId($update),
            default => $update->fileIsTooBig() ? null : $update->fileId(),
        };
        if ($fileId === null) {
            return null;
        }
        try {
            return $this->telegram->download($fileId);
        } catch (TelegramRequestFailed $e) {
            report($e);

            return null; // the user is told: see Conversation::photo()
        }
    }

    private function answer(TelegramUpdate $update, User $user, ?string $file): void
    {
        $chat = (int) $update->chat_id;
        if ($update->kind === TelegramUpdate::PRESS) {
            $message = $this->conversation->press($user, $update->press('data'));
            $this->outbox->answer($chat, $update->press('id'), $message === null ? __('This button no longer works.') : null, "answer:{$update->id}");
            if ($message !== null) {
                $this->outbox->edit($chat, (int) $update->message('message_id'), $message, "edit:{$update->id}");
            }

            return;
        }
        $message = match (true) {
            $update->kind === TelegramUpdate::EDITED => new Message(__('Changing a message changes nothing here. Use the Edit button.')),
            $update->fileId() !== null => $this->conversation->photo($user, $update->text(), $update->id, $file, $update->fileIsTooBig()),
            ! is_string($update->message('text')) => new Message(__('I can only read text, photos and PDF files. Send text, a photo or a PDF file.')),
            default => $this->conversation->say($user, $update->text(), $update->id),
        };
        $this->outbox->send($chat, $message, "say:{$update->id}");
    }

    private function greet(TelegramUpdate $update, User $user): void
    {
        $menu = $this->screens->show($user, ScreenCode::Menu);
        $this->outbox->send((int) $update->chat_id, $menu->above(__('Welcome :name. Your account is linked.', ['name' => $user->name])), "greet:{$update->id}");
    }
}
