<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Shared\ActorContext;
use App\Models\User;
use App\Telegram\Group\GroupInbox;
use App\Telegram\Group\GroupMeaning;
use App\Telegram\Group\TeamMessages;
use App\Telegram\Screens\Button;
use App\Telegram\Screens\Message;
use App\Telegram\Screens\Rows;
use App\Telegram\Transport\SendOptions;
use App\Telegram\Transport\TelegramOutbox;
use App\Telegram\Transport\TelegramUpdate;
use Illuminate\Support\Traits\Localizable;
use Throwable;

/** What someone sent is never lost without a word, even when it could not be handled (NFR-02). */
final readonly class FailedUpdates
{
    use Localizable;

    public function __construct(private AccessGate $gate, private DraftService $drafts, private TelegramOutbox $outbox, private GroupInbox $inbox, private TeamMessages $group) {}

    public function tell(TelegramUpdate $update): void
    {
        if (AccessGate::isGroup($update)) {
            $this->tellGroup($update);

            return;
        }
        $user = $this->gate->check($update);
        if ($user !== null) {
            $this->withLocale($user->locale, fn () => $this->outbox->send((int) $update->chat_id, $this->keep($update, $user), "failed:{$update->id}"));
        }
    }

    /** The group learns only that nothing was saved. What was written opens in the private chat. */
    private function tellGroup(TelegramUpdate $update): void
    {
        $user = $this->gate->inGroup($update);
        if ($user === null) {
            return;
        }
        $draft = $this->isEntry($update) ? $this->draft($update, $user) : null;
        $this->group->post(fn () => $draft === null
            ? new Message(__('Something went wrong and nothing was saved.'))
            : new Message(__('Something went wrong and nothing was saved. Your message is in the unfinished operations.'), Rows::of([Button::link(__('Continue in private'), StartLink::open($draft->reference))])),
            "failed:{$update->id}", new SendOptions(replyTo: $update->kind === TelegramUpdate::MESSAGE ? (int) $update->message('message_id') : null));
    }

    private function isEntry(TelegramUpdate $update): bool
    {
        try {
            return $update->kind === TelegramUpdate::MESSAGE && $this->inbox->meaning($update) === GroupMeaning::Entry;
        } catch (Throwable $e) {
            report($e);

            return $update->text() !== ''; // it could not even be decided: better kept than lost
        }
    }

    private function keep(TelegramUpdate $update, User $user): Message
    {
        $text = $update->text();
        $hasFile = $update->fileId() !== null;
        if ($update->kind !== TelegramUpdate::MESSAGE || str_starts_with($text, '/') || ($text === '' && ! $hasFile)) {
            return new Message(__('Something went wrong and nothing was saved.'), [[Button::menu()]]);
        }
        $draft = $this->draft($update, $user);

        return new Message(__('Something went wrong and nothing was saved. Your message is in the unfinished operations.'), [
            [Button::draft($draft->reference, DraftAction::View, $draft), Button::menu()],
        ]);
    }

    private function draft(TelegramUpdate $update, User $user): OperationDraft
    {
        $actor = ActorContext::telegram($user);
        $draft = $this->drafts->open($actor, null, sourceUpdateId: $update->id, sourceText: $update->text() === '' ? null : $update->text());

        return $update->fileId() === null ? $draft : $this->drafts->receiptLost($actor, $draft);
    }
}
