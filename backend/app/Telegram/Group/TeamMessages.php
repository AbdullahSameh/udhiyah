<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Domain\Drafts\DraftType;
use App\Domain\Team\TeamGroupService;
use App\Presentation\DraftText;
use App\Telegram\Conversation\StartLink;
use App\Telegram\Screens\Button;
use App\Telegram\Screens\Message;
use App\Telegram\Screens\Rows;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\SendOptions;
use App\Telegram\Transport\TelegramOutbox;
use Closure;
use Illuminate\Support\Traits\Localizable;

/** The only way to say something in the team group: in its language, protected, and nothing unless it is active. */
final readonly class TeamMessages
{
    use Localizable;

    public function __construct(private TeamGroupService $groups, private TelegramOutbox $outbox) {}

    /** @param Closure(): Message $message made in the language of the group */
    public function post(Closure $message, string $key, SendOptions $options = new SendOptions): ?OutboxMessage
    {
        $group = $this->groups->get();
        if (! $group->isActive()) {
            return null;
        }

        return $this->withLocale($group->locale, fn () => $this->outbox->send((int) $group->chat_id, $message(), $key,
            new SendOptions($options->silent, true, $options->replyTo, $options->draftId)));
    }

    /** Whether a message is in the group that is linked now. */
    public function isHere(OutboxMessage $message): bool
    {
        return $message->chat_id === $this->groups->get()->chat_id;
    }

    /**
     * Changes a message in the group.
     *
     * @param  Closure(): Message  $message  made in the language of the group
     * @return bool false while Telegram hasn't confirmed the message yet, or when it is in a group that was linked before
     */
    public function rewrite(?OutboxMessage $old, Closure $message, string $key): bool
    {
        if ($old?->telegram_message_id === null || ! $this->isHere($old)) {
            return false;
        }
        $this->withLocale($this->groups->get()->locale, fn () => $this->outbox->edit($old->chat_id, $old->telegram_message_id, $message(), $key, $old->draft_id));

        return true;
    }

    /** The message with the links to the private chat, to be pinned. */
    public function menu(string $key): void
    {
        $this->post(fn () => new Message(implode("\n\n", [
            __('This group is linked to the bot. Every saved operation is posted here.'),
            __('Pin this message: its buttons open your private chat with the bot.'),
        ]), Rows::of([
            Button::link(DraftText::type(DraftType::CustomerPayment), StartLink::start(DraftType::CustomerPayment)),
            Button::link(DraftText::type(DraftType::Reservation), StartLink::start(DraftType::Reservation)),
            Button::link(__('Unfinished operations'), StartLink::pending()),
        ])), $key);
    }
}
