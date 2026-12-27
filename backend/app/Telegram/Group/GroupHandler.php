<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Domain\Shared\ActorContext;
use App\Domain\Team\Exceptions\GroupCodeInvalid;
use App\Domain\Team\TeamGroupService;
use App\Domain\Users\TelegramLinkService;
use App\Telegram\Conversation\AccessGate;
use App\Telegram\Conversation\CallbackData;
use App\Telegram\Jobs\CheckTeamGroup;
use App\Telegram\Transport\TelegramClient;
use App\Telegram\Transport\TelegramOutbox;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;
use Illuminate\Support\Traits\Localizable;

/** Handles what GroupInbox let through. It asks again first: something may have changed since the message was stored. */
final readonly class GroupHandler
{
    use Localizable;

    public function __construct(
        private GroupInbox $inbox,
        private AccessGate $gate,
        private TelegramLinkService $links,
        private TeamGroupService $groups,
        private TeamMessages $messages,
        private GroupQuestions $questions,
        private GroupCards $cards,
        private TeamGroupCheck $check,
        private TelegramClient $telegram,
        private TelegramOutbox $outbox,
    ) {}

    /** Telegram's number of the photo or PDF that has to be fetched for this. Null when none belongs to an operation (yet). */
    public function fileId(TelegramUpdate $update): ?string
    {
        if ($update->kind === TelegramUpdate::PRESS) {
            $press = $this->gate->inGroup($update) === null ? null : CallbackData::decode($update->press('data'));

            return $press === null ? null : $this->cards->photoAccepted($press)?->file_id;
        }

        return $update->fileIsTooBig() || $this->inbox->meaning($update)?->takesFile() !== true ? null : $update->fileId();
    }

    public function handle(TelegramUpdate $update, ?string $file): void
    {
        $this->withLocale($this->groups->get()->locale, function () use ($update, $file): void {
            $meaning = $this->inbox->meaning($update);
            $isHandled = match ($meaning) {
                GroupMeaning::Link => $this->link($update),
                GroupMeaning::Menu => $this->menu($update),
                GroupMeaning::Press => $this->press($update, $file),
                GroupMeaning::Joined => $this->joined($update),
                GroupMeaning::Moved => $this->moved($update),
                null => false,
                default => $this->write($meaning, $update, $file),
            };
            if (! $isHandled) {
                $update->status = UpdateStatus::Ignored;
                $update->payload = null;
            }
        });
    }

    /** Something a user wrote or sent. */
    private function write(GroupMeaning $meaning, TelegramUpdate $update, ?string $file): bool
    {
        $user = $this->gate->inGroup($update);
        if ($user === null) {
            return false;
        }
        if ($meaning === GroupMeaning::Entry) {
            $this->cards->open($update, $user, $file);

            return true;
        }
        $replied = $this->questions->repliedTo($update);
        $card = $replied ?? $this->questions->touchedBy($user);
        if ($meaning === GroupMeaning::Album) {
            $start = $this->inbox->startOfAlbum($update);
            $card = $start === null ? null : $this->cards->openedBy($start);
        }
        $isDone = match ($meaning) {
            GroupMeaning::Reply => $card !== null && ($update->fileId() === null && ! $update->hasUnusableFile() ? $this->cards->answer($card, $user, $update, true) : $this->cards->addFile($card, $user, $update, $file)),
            GroupMeaning::Album => $card !== null && $this->cards->addFile($card, $user, $update, $file),
            GroupMeaning::Answer => $card !== null && ($this->cards->answer($card, $user, $update, false) || $this->cards->hint($card, $update, true)),
            GroupMeaning::Completion => $card !== null && $this->cards->complete($card, $user, $update, $file),
            GroupMeaning::Edited => $this->cards->edited($update),
            GroupMeaning::Photo => $this->cards->photo($card, $user, $update),
            default => $replied === null && ($operation = $this->questions->savedOperation($update)) !== null
                ? $this->cards->tellHowToCorrect($operation, $update)
                : $card !== null && $this->cards->hint($card, $update, $meaning === GroupMeaning::SureHint),
        };

        // Of these only the fact that something was said may stay.
        return $isDone && ! $meaning->isHint() && ! in_array($meaning, [GroupMeaning::Edited, GroupMeaning::Photo], true);
    }

    private function press(TelegramUpdate $update, ?string $file): bool
    {
        $user = $this->gate->user($update);
        $press = CallbackData::decode($update->press('data'));
        $notice = match (true) {
            $user === null => __('Only users of the system can press this.'),
            ! $this->groups->get()->isActive() => __('The group is paused.'),
            $press === null => __('This button no longer works.'),
            default => $this->cards->press($user, $press, $update, $file),
        };
        $this->outbox->answer((int) $update->chat_id, $update->press('id'), $notice, "answer:{$update->id}");
        if ($user === null) {
            $update->telegram_user_id = null;
        }

        return $user !== null;
    }

    /** A wrong code gets no answer: strangers' groups learn nothing. */
    private function link(TelegramUpdate $update): bool
    {
        $user = $this->gate->user($update);
        if ($user === null) {
            return false;
        }
        try {
            $this->groups->link((string) GroupInbox::command($update, 'start'), ActorContext::telegram($user), (int) $update->chat_id, (string) $update->message('chat.title'));
        } catch (GroupCodeInvalid) {
            return false;
        }
        $this->cards->forgetOtherGroups((int) $update->chat_id);
        $this->messages->menu("group:welcome:{$update->id}");
        CheckTeamGroup::dispatch()->afterCommit();
        $update->payload = null; // it holds the code

        return true;
    }

    /** Nothing about who came is kept. */
    private function joined(TelegramUpdate $update): bool
    {
        $isKnown = fn (mixed $member): bool => is_array($member) && (($id = $member['id'] ?? 0) === $this->telegram->botId() || $this->links->userFor((int) $id) !== null);
        if (! array_all((array) $update->message('new_chat_members'), $isKnown)) {
            $this->check->pause();
        }
        $update->telegram_user_id = null;

        return false;
    }

    private function moved(TelegramUpdate $update): bool
    {
        $this->check->moveTo((int) $update->chat_id, (int) $update->message('migrate_to_chat_id'));

        return false;
    }

    private function menu(TelegramUpdate $update): bool
    {
        $this->messages->menu("group:menu:{$update->id}");

        return true;
    }
}
