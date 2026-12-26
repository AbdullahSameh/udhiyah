<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Drafts\DraftService;
use App\Domain\Shared\ActorContext;
use App\Models\User;
use App\Telegram\Screens\Button;
use App\Telegram\Screens\Message;
use App\Telegram\Transport\TelegramOutbox;
use App\Telegram\Transport\TelegramUpdate;
use Illuminate\Support\Traits\Localizable;

/** What someone sent is never lost without a word, even when it could not be handled (NFR-02). */
final readonly class FailedUpdates
{
    use Localizable;

    public function __construct(private AccessGate $gate, private DraftService $drafts, private TelegramOutbox $outbox) {}

    public function tell(TelegramUpdate $update): void
    {
        $user = $this->gate->check($update);
        if ($user !== null) {
            $this->withLocale($user->locale, fn () => $this->outbox->send((int) $update->chat_id, $this->keep($update, $user), "failed:{$update->id}"));
        }
    }

    private function keep(TelegramUpdate $update, User $user): Message
    {
        $text = $update->text();
        $hasFile = $update->fileId() !== null;
        if ($update->kind !== TelegramUpdate::MESSAGE || str_starts_with($text, '/') || ($text === '' && ! $hasFile)) {
            return new Message(__('Something went wrong and nothing was saved.'), [[Button::menu()]]);
        }
        $actor = ActorContext::telegram($user);
        $draft = $this->drafts->open($actor, null, sourceUpdateId: $update->id, sourceText: $text === '' ? null : $text);
        if ($hasFile) {
            $draft = $this->drafts->receiptLost($actor, $draft);
        }

        return new Message(__('Something went wrong and nothing was saved. Your message is in the unfinished operations.'), [
            [Button::draft($draft->reference, DraftAction::View, $draft), Button::menu()],
        ]);
    }
}
