<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Domain\Audit\AuditLog;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\Intake\IntakeService;
use App\Domain\Drafts\Intake\MessageKind;
use App\Domain\Drafts\Intake\MessageReader;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Shared\ActorContext;
use App\Models\User;
use App\Support\Exceptions\UserFacingException;
use App\Telegram\Conversation\CallbackData;
use App\Telegram\Conversation\CallbackKind;
use App\Telegram\Conversation\DraftAction;
use App\Telegram\Conversation\DraftDialog;
use App\Telegram\Conversation\ReceivedFile;
use App\Telegram\Screens\Message;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\OutboxStatus;
use App\Telegram\Transport\SendOptions;
use App\Telegram\Transport\TelegramOutbox;
use App\Telegram\Transport\TelegramUpdate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Shows operations on cards in the team group and takes the answers. What is asked, checked and saved is the dialog of
 * the private chat; only where it is remembered and how it is shown differ.
 */
class GroupCards
{
    private const int MAX_PER_REFRESH = 10;

    public function __construct(
        private readonly DraftService $drafts,
        private readonly IntakeService $intake,
        private readonly MessageReader $messages,
        private readonly GroupQuestions $questions,
        private readonly CardMessage $texts,
        private readonly TeamMessages $group,
        private readonly TelegramOutbox $outbox,
        private readonly HeldPhotos $photos,
    ) {}

    /** Opens an operation with everything the message says. */
    public function open(TelegramUpdate $update, User $user, ?string $path): void
    {
        $actor = ActorContext::telegram($user);
        $facts = $this->messages->read($update->text());
        $file = $this->file($actor, $update, $path);
        $read = $this->intake->open($actor, $update->text(), $facts->kindInGroup(), $update->id, $file?->attachment, $file !== null && $file->attachment === null);

        $card = new GroupCard(['draft_id' => $read->draft->id, 'source_message_id' => (int) $update->message('message_id'), 'data' => []]);
        if ($facts->inGroup() === MessageKind::Unclear) {
            $card->data = [GroupCard::GUESSED => $read->draft->version];
        }
        $card->touchedBy($user);
        $aboutPhoto = $this->photos->claim($read->draft, $update, $user);
        $message = $this->dialog($card)->show($user, $read->draft, self::above($file?->problem, $aboutPhoto, DraftDialog::problems($read->problems)));
        $this->post($card, $message, $update, new SendOptions(replyTo: $card->source_message_id));
    }

    /** Returns what the person who pressed is told, if anything. */
    public function press(User $user, CallbackData $press, TelegramUpdate $update, ?string $path): ?string
    {
        $card = $press->kind === CallbackKind::Draft && CardMessage::allows($press) ? $this->lock($press->id) : null;
        if ($card !== null) {
            $this->noteArrival($card, (int) $update->message('message_id'));
        }
        if ($card === null || ! $this->isNewest($card, (int) $update->message('message_id'))) {
            return __('This button no longer works.');
        }
        if ($press->action === DraftAction::NotAnOperation) {
            return $this->discard($user, $card, $press);
        }
        if ($press->action === DraftAction::HeldPhoto) {
            return $this->answerPhoto($user, $card, $press, $update, $path);
        }
        if (in_array($press->action, [DraftAction::Confirm, DraftAction::Accept], true) && $this->photos->isAsked($card->draft)) {
            return __('This button no longer works.'); // the photo comes first
        }
        $message = $this->dialog($card)->press($user, $press);
        $card->touchedBy($user);
        $this->rewrite($card, $message, "card:press:{$update->id}");

        return null;
    }

    /** A typed answer. False when it changed nothing and nobody was told: it was talk after all. */
    public function answer(GroupCard $found, User $user, TelegramUpdate $update, bool $isReply): bool
    {
        $card = $this->lock($found->draft_id);
        if ($card === null || ! $card->draft->isOpen() || $card->awaiting === null) {
            return false;
        }
        $version = $card->draft->version;
        $asked = new CardMemory($card)->of($user);
        $message = $this->dialog($card)->type($user, $asked, $card->draft, $update->text());
        if (! $isReply && $card->draft->fresh()?->version === $version) {
            return false;
        }
        $card->touchedBy($user);
        $this->post($card, $message, $update);

        return true;
    }

    /** A message that gives something the card still misses, maybe under a photo. */
    public function complete(GroupCard $found, User $user, TelegramUpdate $update, ?string $path): bool
    {
        $card = $this->lock($found->draft_id);
        if ($card === null || ! $this->intake->completes($card->draft, $update->text())) {
            return false;
        }
        $read = $this->intake->complete(ActorContext::telegram($user), $card->draft, $update->text(), $card->draft->version);
        [$draft, $notice] = $this->withFile($user, $read->draft, $update, $path);
        $card->touchedBy($user);
        $this->post($card, $this->dialog($card)->show($user, $draft, self::above($notice, DraftDialog::problems($read->problems))), $update);

        return true;
    }

    /** A photo that surely belongs to this card: a reply to it, or the rest of an album. */
    public function addFile(GroupCard $found, User $user, TelegramUpdate $update, ?string $path): bool
    {
        $card = $this->lock($found->draft_id);
        if ($card === null || ! $card->draft->isOpen()) {
            return false;
        }
        [$draft, $notice] = $this->withFile($user, $card->draft, $update, $path);
        $asked = $card->awaiting;
        $isAnswer = $update->text() !== '' && $asked !== null && $this->drafts->field($draft, $asked)?->kind !== FieldKind::File;
        $card->setRelation('draft', $draft);
        $memory = new CardMemory($card);
        if ($isAnswer) {
            $memory->expect($user, $draft, $asked, $memory->of($user)->data); // the text under the photo answers the question
        }
        $message = $isAnswer
            ? $this->dialog($card)->type($user, $memory->of($user), $draft, $update->text())
            : $this->dialog($card)->show($user, $draft, $notice);
        $card->touchedBy($user);
        $this->post($card, $isAnswer && $notice !== null ? $message->above($notice) : $message, $update);

        return true;
    }

    /**
     * Adds what was sent with a message to its operation.
     *
     * @return array{OperationDraft, string|null} and what has to be said about it
     */
    private function withFile(User $user, OperationDraft $draft, TelegramUpdate $update, ?string $path): array
    {
        $actor = ActorContext::telegram($user);
        $file = $this->drafts->acceptsReceipts($draft) ? $this->file($actor, $update, $path) : null;

        return match (true) {
            $update->fileId() === null && ! $update->hasUnusableFile() => [$draft, null],
            $file === null => [$draft, __('This operation takes no receipt: receipts are kept only with a payment.')],
            $file->attachment !== null => [$this->drafts->addReceipt($actor, $draft, $file->attachment), null],
            $file->isRefused => [$draft, $file->problem],
            default => [$this->drafts->receiptLost($actor, $draft), $file->problem],
        };
    }

    private function file(ActorContext $actor, TelegramUpdate $update, ?string $path): ?ReceivedFile
    {
        return $update->fileId() === null && ! $update->hasUnusableFile() ? null : ReceivedFile::take($actor, $path, $update->fileIsTooBig() || $update->hasUnusableFile());
    }

    /** A photo without an operation: the open card of this person asks about it, or it waits for their next message. */
    public function photo(?GroupCard $found, User $user, TelegramUpdate $update): bool
    {
        $photo = $this->photos->hold($update, $user);
        $card = $found === null ? null : $this->lock($found->draft_id);
        if ($card === null) {
            return true;
        }
        $isRest = $photo->album !== null && ($card->data[GroupCard::ALBUM] ?? null) === $photo->album;
        if ($isRest) {
            $photo->delete(); // said already

            return true;
        }
        if (! $this->photos->canHaveOne($card->draft)) {
            return true;
        }
        $other = $this->photos->ofDraft($card->draft);
        if ($other === null) {
            $notice = $this->photos->give($photo, $card->draft);
        } else {
            $other->delete();
            $photo->delete();
            $card->data = [...$card->data, GroupCard::ALBUM => $photo->album];
            $notice = __('More than one photo arrived. Send the right receipt as a reply to this card.');
        }
        $card->touchedBy($user);
        $this->post($card, $this->dialog($card)->show($user, $card->draft, $notice), $update);

        return true;
    }

    /** The photo that a press on [Yes, attach it] is about. It is fetched before the transaction. */
    public function photoAccepted(CallbackData $press): ?HeldPhoto
    {
        $draft = $press->kind === CallbackKind::Draft && $press->action === DraftAction::HeldPhoto && $press->argument === CardMessage::YES ? OperationDraft::query()->find($press->id) : null;

        return $draft?->isOpen() === true ? $this->photos->ofDraft($draft) : null;
    }

    private function answerPhoto(User $user, GroupCard $card, CallbackData $press, TelegramUpdate $update, ?string $path): ?string
    {
        $actor = ActorContext::telegram($user);
        $draft = $card->draft;
        $photo = $draft->isOpen() ? $this->photos->ofDraft($draft) : null;
        if ($photo === null) {
            return __('This button no longer works.');
        }
        $notice = null;
        if ($press->argument === CardMessage::YES) {
            $photo->delete();
            $file = ReceivedFile::take($actor, $path, false);
            $notice = $file->problem;
            $draft = match (true) {
                $file->attachment !== null => $this->drafts->addReceipt($actor, $draft, $file->attachment),
                $file->isRefused => $draft,
                default => $this->drafts->receiptLost($actor, $draft),
            };
        } else {
            $this->photos->refuse($photo);
        }
        $card->touchedBy($user);
        $this->rewrite($card, $this->dialog($card)->show($user, $draft, $notice), "card:press:{$update->id}");

        return null;
    }

    /** Says how to answer. $isSure: it was a reply, or may be an operation, so it is said every time. */
    public function hint(GroupCard $found, TelegramUpdate $update, bool $isSure): bool
    {
        $card = $this->lock($found->draft_id);
        if ($card === null || ! $card->draft->isOpen() || (! $isSure && ! $this->questions->needsHint($card))) {
            return false;
        }
        $card->data = [...$card->data, GroupCard::HINTED => GroupQuestions::question($card)];
        $card->save();
        $this->group->post(fn () => new Message($this->texts->hint($card)), "hint:{$update->id}", new SendOptions(replyTo: (int) $update->message('message_id')));

        return true;
    }

    /** Changing what was written changes nothing, and whoever does it must not believe it did. Said once per message. */
    public function edited(TelegramUpdate $update): bool
    {
        $card = $this->questions->openedByMessage($update);
        $operation = $card?->draft->state === DraftState::Posted ? self::operationOf($card->draft) : null;
        if ($operation !== null) {
            return $this->tellHowToCorrect($operation, $update, __('Changing the message does not change what was saved.'), "edited:{$update->chat_id}:{$update->message('message_id')}:saved");
        }
        $text = $card?->draft->isOpen() === true
            ? __('Changing the message changes nothing on the card. Answer the card, or use its buttons.')
            : __('The bot does not read changes to a message. Write it again in a new message.');
        $this->group->post(fn () => new Message($text), "edited:{$update->chat_id}:{$update->message('message_id')}", new SendOptions(replyTo: (int) $update->message('message_id')));

        return true;
    }

    /** With the buttons of the notice. */
    public function tellHowToCorrect(int $operation, TelegramUpdate $update, ?string $above = null, ?string $key = null): bool
    {
        $notice = NoticeMessage::notice($operation);
        $rows = $notice === null ? [] : NoticeMessage::for($notice)->rows;
        $text = implode("\n", array_filter([$above, __('This operation is saved already. To correct it, use these buttons.')]));
        $this->group->post(fn () => new Message($text, $rows), $key ?? "wrong:{$update->id}", new SendOptions(replyTo: (int) $update->message('message_id')));

        return true;
    }

    /** Another group was linked. What is open there is finished in private, and its notice comes to the new group. */
    public function forgetOtherGroups(int $chat): void
    {
        GroupCard::query()->whereDoesntHave('message', fn (Builder $message) => $message->where('chat_id', $chat))->delete();
        HeldPhoto::query()->where('chat_id', '!=', $chat)->delete();
    }

    /** Writes every card again whose operation was changed or finished somewhere else. */
    public function refresh(): void
    {
        $ids = GroupCard::query()->join('operation_drafts', 'operation_drafts.id', '=', 'telegram_group_cards.draft_id')
            ->where(fn (Builder $q) => $q->whereRaw("telegram_group_cards.shown IS DISTINCT FROM operation_drafts.version || ':' || operation_drafts.state")
                ->orWhereNotNull('telegram_group_cards.data->'.GroupCard::SHRINK))
            ->orderBy('operation_drafts.updated_at')->limit(self::MAX_PER_REFRESH)->pluck('telegram_group_cards.draft_id');
        foreach ($ids as $id) {
            try {
                DB::transaction(fn () => $this->refreshOne($id));
            } catch (Throwable $e) {
                report($e); // the next one must not wait for it
            }
        }
    }

    private function refreshOne(int $draftId): void
    {
        $card = GroupCard::query()->lock('FOR UPDATE SKIP LOCKED')->find($draftId);
        if ($card === null) {
            return; // whoever holds it writes the newer text
        }
        $card->load(['draft', 'message']);
        $this->shrink($card);
        $isLost = $card->message === null || ($card->message->telegram_message_id === null && $card->message->status === OutboxStatus::Failed);
        if ($card->outbox_id === null && $card->draft->isOpen()) {
            $this->again($card);

            return;
        }
        if ($isLost) {
            $card->shown = GroupCard::stateOf($card->draft); // there is no card: a saved operation is told like any other
            $card->save();

            return;
        }
        if ($card->shown !== GroupCard::stateOf($card->draft) && $card->message?->telegram_message_id !== null) {
            $shown = $this->dialog($card)->show($card->draft->updatedBy, $card->draft);
            $this->rewrite($card, $shown, "card:{$draftId}:".GroupCard::stateOf($card->draft));
        } else {
            $card->save();
        }
    }

    /** Its message is in the chat the group had before: it is written again in the new one. */
    private function again(GroupCard $card): void
    {
        $shown = $this->dialog($card)->show($card->draft->updatedBy, $card->draft);
        $sent = $this->group->post(fn () => $this->texts->of($card, $shown), "card:{$card->draft_id}:again:".Str::ulid(), new SendOptions(draftId: $card->draft_id));
        if ($sent !== null) {
            $card->outbox_id = $sent->id;
            $this->written($card);
        }
    }

    /** The card of the operation that this update opened. */
    public function openedBy(TelegramUpdate $update): ?GroupCard
    {
        return GroupCard::query()->with('draft')->whereHas('draft', fn (Builder $draft) => $draft->where('source_update_id', $update->id))->first();
    }

    /** Nothing about a message that was no operation remains: not the text, not the card, not a photo. */
    private function discard(User $user, GroupCard $card, CallbackData $press): ?string
    {
        $draft = $card->draft;
        if (($card->data[GroupCard::GUESSED] ?? null) !== $draft->version) {
            return __('This button no longer works.');
        }
        try {
            $messages = OutboxMessage::query()->where('draft_id', $draft->id)->pluck('id');
            $this->drafts->discard(ActorContext::telegram($user), $draft, $press->version);
        } catch (UserFacingException $e) {
            return $e->userMessage();
        }
        TelegramUpdate::query()->whereKey($draft->source_update_id)->update(['payload' => null]);
        $gone = new Message(__('All right, nothing was recorded.'));
        OutboxMessage::query()->whereKey($messages)->each(fn (OutboxMessage $m) => $m->update(['payload' => [...array_intersect_key($m->payload, ['chat_id' => 1, 'message_id' => 1]), ...$gone->toParams()]]));
        if ($card->message?->telegram_message_id !== null) {
            $this->outbox->edit($card->message->chat_id, $card->message->telegram_message_id, $gone, "card:gone:{$draft->id}");
        }

        return null;
    }

    private function lock(int $draftId): ?GroupCard
    {
        $card = GroupCard::query()->lockForUpdate()->find($draftId);
        $card?->load(['draft', 'message']);

        return $card;
    }

    private function dialog(GroupCard $card): DraftDialog
    {
        return app()->makeWith(DraftDialog::class, ['sessions' => new CardMemory($card)]);
    }

    /** A press proves that the card arrived, also when the answer of Telegram got lost. It must not be sent again. */
    private function noteArrival(GroupCard $card, int $messageId): void
    {
        $message = $card->message;
        if ($message?->status === OutboxStatus::Pending && $message->telegram_message_id === null
            && ! OutboxMessage::query()->where(['chat_id' => $message->chat_id, 'telegram_message_id' => $messageId])->exists()) {
            $message->update(['telegram_message_id' => $messageId, 'status' => OutboxStatus::Sent, 'sent_at' => now()]);
        }
    }

    /** False for an older message of the card. */
    private function isNewest(GroupCard $card, int $messageId): bool
    {
        $pressed = OutboxMessage::query()->where(['chat_id' => $card->message?->chat_id, 'telegram_message_id' => $messageId])->whereNotNull('draft_id')->orderBy('id')->value('id');

        return $pressed === null || $pressed === $card->outbox_id; // null: sent, but not noted down yet
    }

    /** Shows the card below what was written, and takes the buttons off the old one (A-44). */
    private function post(GroupCard $card, Message $shown, TelegramUpdate $update, SendOptions $options = new SendOptions): void
    {
        $draft = $card->draft()->firstOrFail();
        $card->setRelation('draft', $draft);
        $this->photos->settle($draft);
        if ($card->outbox_id !== null) {
            $card->data = [...$card->data, GroupCard::SHRINK => [...($card->data[GroupCard::SHRINK] ?? []), $card->outbox_id]];
            $this->shrink($card);
        }
        $sent = $this->group->post(fn () => $this->texts->of($card, $shown), "card:{$update->id}", new SendOptions(replyTo: $options->replyTo, draftId: $draft->id));
        if ($sent === null) {
            throw new NotToldYet;
        }
        $card->outbox_id = $sent->id;
        $this->written($card);
    }

    /** Changes the card where it is. */
    private function rewrite(GroupCard $card, Message $shown, string $key): void
    {
        $draft = $card->draft()->firstOrFail();
        $card->setRelation('draft', $draft);
        $this->photos->settle($draft);
        if ($this->group->rewrite($card->message, fn () => $this->texts->of($card, $shown), $key)) {
            $this->written($card);
        } else {
            $card->save(); // refresh() writes it as soon as Telegram has confirmed the message
        }
    }

    private function written(GroupCard $card): void
    {
        $card->shown = GroupCard::stateOf($card->draft);
        $card->save();
        $operation = $card->draft->state === DraftState::Posted ? self::operationOf($card->draft) : null;
        if ($operation !== null) {
            // The card is the notice: nothing is told twice.
            AnnouncedOperation::query()->insertOrIgnore(['operation_id' => $operation, 'outbox_id' => $card->outbox_id, 'announced_at' => now()]);
        }
    }

    /** Older messages of the card shrink to one line without buttons. One that Telegram hasn't confirmed yet waits. The caller saves the card. */
    private function shrink(GroupCard $card): void
    {
        $waiting = [];
        foreach (OutboxMessage::query()->whereKey($card->data[GroupCard::SHRINK] ?? [])->get() as $old) {
            $isDone = $this->group->rewrite($old, fn () => $this->texts->moved($card), "card:moved:{$old->id}");
            if (! $isDone && $old->status !== OutboxStatus::Failed && $this->group->isHere($old)) {
                $waiting[] = $old->id;
            }
        }
        $card->data = [...array_diff_key($card->data, [GroupCard::SHRINK => 1]), ...($waiting === [] ? [] : [GroupCard::SHRINK => $waiting])];
    }

    /** The number under which the log has everything that saving this operation did. */
    public static function operationOf(OperationDraft $draft): ?int
    {
        return AuditLog::query()->where(['entity_type' => 'operation_draft', 'entity_id' => $draft->id, 'action' => 'draft.posted'])->value('operation_id');
    }

    private static function above(?string ...$notices): ?string
    {
        return implode("\n", array_filter($notices)) ?: null;
    }
}
