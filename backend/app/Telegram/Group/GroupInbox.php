<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\Intake\IntakeService;
use App\Domain\Drafts\Intake\MessageKind;
use App\Domain\Drafts\Intake\MessageReader;
use App\Domain\Team\TeamGroupService;
use App\Models\User;
use App\Telegram\Conversation\AccessGate;
use App\Telegram\Conversation\AnswerReader;
use App\Telegram\Transport\TelegramUpdate;
use App\Telegram\Transport\UpdateStatus;

/**
 * Decides what something in a group is, before anything of it is stored: what people talk about is never kept (D-42).
 * It is asked again when the message is handled, because a card may have changed since.
 */
class GroupInbox
{
    /** An album arrives within seconds. */
    private const int ALBUM_MINUTES = 5;

    public function __construct(
        private readonly AccessGate $gate,
        private readonly MessageReader $messages,
        private readonly IntakeService $intake,
        private readonly AnswerReader $answers,
        private readonly GroupQuestions $questions,
        private readonly TeamGroupService $groups,
    ) {}

    /** Null: not for the bot. */
    public function meaning(TelegramUpdate $update): ?GroupMeaning
    {
        if ($update->kind === TelegramUpdate::MESSAGE && self::command($update, 'start') !== null) {
            return $this->gate->user($update) === null ? null : GroupMeaning::Link;
        }
        if ($update->kind === TelegramUpdate::PRESS) {
            return $this->gate->isTeamGroup($update) ? GroupMeaning::Press : null; // of a stranger too: they get a refusal
        }
        if ($update->kind === TelegramUpdate::MESSAGE && $this->gate->isTeamGroup($update)) {
            if (is_array($update->message('new_chat_members'))) {
                return GroupMeaning::Joined;
            }
            if (is_int($update->message('migrate_to_chat_id'))) {
                return GroupMeaning::Moved;
            }
        }
        if (! $this->groups->get()->isActive()) {
            return null;
        }
        $user = $this->gate->inGroup($update);

        return match (true) {
            $user === null => null,
            $update->kind === TelegramUpdate::EDITED => $this->questions->wasUsed($update) || $this->messages->read($update->text())->inGroup() !== MessageKind::Talk ? GroupMeaning::Edited : null,
            $update->kind !== TelegramUpdate::MESSAGE => null,
            $update->hint() !== null => $update->hint() ? GroupMeaning::SureHint : GroupMeaning::Hint,
            self::command($update, 'menu') !== null => GroupMeaning::Menu,
            str_starts_with($update->text(), '/') => null,
            $update->fileId() !== null || $update->hasUnusableFile() => $this->photo($update, $user),
            is_string($update->message('text')) => $this->text($update, $user),
            default => null,
        };
    }

    /** What follows the command, when it is meant for this bot. Null when the message isn't this command. */
    public static function command(TelegramUpdate $update, string $name): ?string
    {
        if (preg_match('/^\/'.$name.'(?:@(\w+))?(?:\s+(\S+))?\s*$/i', $update->text(), $m) !== 1) {
            return null;
        }
        $bot = $m[1] ?? '';

        return $bot === '' || strcasecmp($bot, config()->string('telegram.username')) === 0 ? ($m[2] ?? '') : null;
    }

    private function photo(TelegramUpdate $update, User $user): ?GroupMeaning
    {
        $card = $this->questions->repliedTo($update);
        $kind = $this->messages->read($update->text())->inGroup();

        return match (true) {
            $card !== null => match (true) {
                $update->text() !== '' && $this->intake->completes($card->draft, $update->text()) => GroupMeaning::Completion,
                $this->isOther($card, $update->text()) => GroupMeaning::Entry,
                default => GroupMeaning::Reply,
            },
            $update->text() !== '' && $this->completesOwn($update, $user) => GroupMeaning::Completion,
            $kind !== MessageKind::Talk => GroupMeaning::Entry,
            $update->hasUnusableFile() => null, // a file between colleagues
            $this->startOfAlbum($update) !== null => GroupMeaning::Album,
            default => GroupMeaning::Photo,
        };
    }

    private function completesOwn(TelegramUpdate $update, User $user): bool
    {
        $card = $update->isReplyToOther() ? null : $this->questions->touchedBy($user);

        return $card !== null && $this->intake->completes($card->draft, $update->text());
    }

    private function text(TelegramUpdate $update, User $user): ?GroupMeaning
    {
        $text = $update->text();
        $facts = $this->messages->read($text);
        $replied = $this->questions->repliedTo($update);
        if ($replied !== null) {
            return match (true) {
                $this->intake->completes($replied->draft, $text) => GroupMeaning::Completion,
                $this->isOther($replied, $text) => GroupMeaning::Entry,
                $replied->awaiting !== null => GroupMeaning::Reply,
                default => GroupMeaning::SureHint,
            };
        }
        if ($this->messages->saysWrong($text) && $this->questions->savedOperation($update) !== null) {
            return GroupMeaning::SureHint;
        }
        $card = $update->isReplyToOther() ? null : $this->questions->touchedBy($user);
        if ($card !== null) {
            $kind = $this->questions->kindAsked($card);
            if ($kind !== null && $this->answers->isOnly($kind, $text)) {
                return GroupMeaning::Answer;
            }
            if ($this->intake->completes($card->draft, $text)) {
                return GroupMeaning::Completion;
            }
        }
        $kind = $facts->inGroup();
        // "5000 is a lot" while a card waits: it may be meant as an answer, but it opens no second card.
        if ($kind === MessageKind::Unclear && $card !== null && ! $facts->isMoreThanAnAmount()) {
            return GroupMeaning::SureHint;
        }

        return match (true) {
            $kind !== MessageKind::Talk => GroupMeaning::Entry,
            ! $update->isReplyToOther() && $this->mayAnswerWhatIsComing($update, $text) => GroupMeaning::Answer,
            $card !== null && $this->questions->needsHint($card) => GroupMeaning::Hint,
            default => null,
        };
    }

    /** True when a reply to this card is an operation of its own (A-31). */
    private function isOther(GroupCard $card, string $text): bool
    {
        return $this->messages->read($text)->isClearlyNew(in_array($this->questions->kindAsked($card), [FieldKind::Text, FieldKind::Reason, FieldKind::Name], true));
    }

    /** The message before it still waits for the worker, so its card isn't there yet. Decided again when it is handled. */
    private function mayAnswerWhatIsComing(TelegramUpdate $update, string $text): bool
    {
        return array_any([FieldKind::Phone, FieldKind::Money, FieldKind::Share, FieldKind::Method, FieldKind::Date], fn (FieldKind $kind) => $this->answers->isOnly($kind, $text))
            && TelegramUpdate::query()->where(['telegram_user_id' => $update->telegram_user_id, 'chat_id' => $update->chat_id, 'status' => UpdateStatus::Received])
                ->when($update->exists, fn ($query) => $query->where('update_id', '<', $update->update_id))->exists();
    }

    /** The message whose caption opened an operation, for another photo of the same album. */
    public function startOfAlbum(TelegramUpdate $update): ?TelegramUpdate
    {
        $album = $update->message('media_group_id');

        return ! is_string($album) ? null : TelegramUpdate::query()
            ->where(['telegram_user_id' => $update->telegram_user_id, 'chat_id' => $update->chat_id, 'payload->message->media_group_id' => $album])
            ->whereNotNull('payload->message->caption')->where('received_at', '>', now()->subMinutes(self::ALBUM_MINUTES))
            ->when($update->exists, fn ($query) => $query->whereKeyNot($update->id))->orderBy('update_id')->first();
    }
}
