<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\FieldKind;
use App\Models\User;
use App\Telegram\Transport\OutboxMessage;
use App\Telegram\Transport\TelegramUpdate;
use Illuminate\Database\Eloquent\Builder;

/** Finds the open card a message is about. It only reads. */
final readonly class GroupQuestions
{
    /** How long an answer without a reply is taken from the person who touched the card last. */
    private const int ANSWER_MINUTES = 60;

    /** How long after that something else they write may be meant as an answer. */
    private const int HINT_MINUTES = 10;

    public function __construct(private DraftService $drafts) {}

    /** The open card this message replies to, also when a newer message shows the card by now. */
    public function repliedTo(TelegramUpdate $update): ?GroupCard
    {
        $message = $update->message('reply_to_message.message_id');
        $draft = ! is_int($message) ? null : OutboxMessage::query()->where(['chat_id' => $update->chat_id, 'telegram_message_id' => $message])->whereNotNull('draft_id')->value('draft_id');

        return $draft === null ? null : self::open()->find($draft);
    }

    /** The open card this person touched last, as long as nobody else touched it since. */
    public function touchedBy(User $user): ?GroupCard
    {
        return self::open()->where('touched_by_user_id', $user->id)->where('touched_at', '>', now()->subMinutes(self::ANSWER_MINUTES))
            ->orderByDesc('touched_at')->orderByDesc('draft_id')->first();
    }

    /** What the card asks for. Null when it waits for a tap only. */
    public function kindAsked(GroupCard $card): ?FieldKind
    {
        return $card->awaiting === null ? null : $this->drafts->field($card->draft, $card->awaiting)?->kind;
    }

    /** Once per question, and only shortly after it was asked. */
    public function needsHint(GroupCard $card): bool
    {
        return $card->touched_at->greaterThan(now()->subMinutes(self::HINT_MINUTES)) && ($card->data[GroupCard::HINTED] ?? null) !== self::question($card);
    }

    /** Tells one question of a card from the next. */
    public static function question(GroupCard $card): string
    {
        return "{$card->draft->version}:{$card->awaiting}";
    }

    /** The message that was changed opened an operation or answered something. */
    public function wasUsed(TelegramUpdate $edited): bool
    {
        return $this->openedByMessage($edited) !== null || TelegramUpdate::query()
            ->where(['telegram_user_id' => $edited->telegram_user_id, 'chat_id' => $edited->chat_id, 'payload->message->message_id' => $edited->message('message_id')])
            ->where(fn (Builder $q) => $q->whereNotNull('payload->message->text')->orWhereNotNull('payload->message->caption'))->exists();
    }

    /** The card of an operation this message opened, unless it was cancelled. */
    public function openedByMessage(TelegramUpdate $update): ?GroupCard
    {
        return GroupCard::query()->with('draft')->where('source_message_id', $update->message('message_id'))
            ->whereHas('draft', fn (Builder $draft) => $draft->whereIn('state', [...DraftState::open(), DraftState::Posted]))->first();
    }

    /** The number of the saved operation whose notice this message replies to. */
    public function savedOperation(TelegramUpdate $update): ?int
    {
        $message = $update->message('reply_to_message.message_id');

        return ! is_int($message) ? null : AnnouncedOperation::query()
            ->whereIn('outbox_id', OutboxMessage::query()->where(['chat_id' => $update->chat_id, 'telegram_message_id' => $message])->select('id'))->value('operation_id');
    }

    /** @return Builder<GroupCard> */
    private static function open(): Builder
    {
        return GroupCard::query()->with('draft')->whereHas('draft', fn (Builder $draft) => $draft->whereIn('state', DraftState::open()));
    }
}
