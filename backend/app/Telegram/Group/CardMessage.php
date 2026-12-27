<?php

declare(strict_types=1);

namespace App\Telegram\Group;

use App\Domain\Drafts\CustomerAnswer;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\Intake\MessageReader;
use App\Domain\Drafts\OperationDraft;
use App\Models\User;
use App\Presentation\DraftSummary;
use App\Presentation\DraftText;
use App\Telegram\Conversation\Asked;
use App\Telegram\Conversation\CallbackData;
use App\Telegram\Conversation\CallbackKind;
use App\Telegram\Conversation\DraftAction;
use App\Telegram\Conversation\StartLink;
use App\Telegram\Screens\Button;
use App\Telegram\Screens\Message;
use App\Telegram\Transport\OutboxMessage;
use Illuminate\Support\Arr;

/** The words and buttons of a card in the group, made from what the dialog would show in a private chat. */
final readonly class CardMessage
{
    /** What is finished in the group (A-41). */
    private const array TYPES = [DraftType::CustomerPayment, DraftType::Reservation];

    /** These lead to lists and screens that belong in the private chat. */
    private const array PRIVATE_ACTIONS = [DraftAction::Edit, DraftAction::OtherKind, DraftAction::AddPhone];

    public function __construct(private DraftSummary $summary, private DraftService $drafts, private MessageReader $messages, private HeldPhotos $photos) {}

    public const string YES = 'yes';

    private const string NO = 'no';

    /** Whether a button may be on a card, and a press from one is taken. */
    public static function allows(CallbackData $press): bool
    {
        return $press->kind === CallbackKind::Draft && ! in_array($press->action, self::PRIVATE_ACTIONS, true)
            && ($press->action !== DraftAction::Kind || in_array(DraftType::tryFrom($press->argument), self::TYPES, true));
    }

    public function of(GroupCard $card, Message $shown): Message
    {
        $draft = $card->draft;

        return match (true) {
            $draft->state === DraftState::Posted => $this->saved($draft),
            ! $draft->isOpen() => new Message(__(':kind — cancelled by :name. Nothing was saved.', ['kind' => DraftText::type($draft->type), 'name' => $draft->cancelledBy->name ?? __('The system')])),
            $draft->type !== null && ! in_array($draft->type, self::TYPES, true) => $this->continuedInPrivate($draft),
            default => $this->open($card, $draft, $shown),
        };
    }

    /** What is left of an older message of the card. */
    public function moved(GroupCard $card): Message
    {
        return new Message('⬇️ '.__(':kind: the card is further down.', ['kind' => DraftText::type($card->draft->type)]));
    }

    public function hint(GroupCard $card): string
    {
        if ($card->awaiting !== null && ! $this->photos->isAsked($card->draft)) {
            return __('If this answers the question, write it as a reply to the card.');
        }
        // As it looks now: pressing a button changes the message.
        $latest = OutboxMessage::query()->where('draft_id', $card->draft_id)
            ->where(fn ($q) => $q->whereKey($card->outbox_id)->orWhere('payload->message_id', $card->message->telegram_message_id ?? 0))->orderByDesc('id')->first();
        $canConfirm = str_contains((string) json_encode($latest?->payload), '|'.DraftAction::Confirm->value.'|');

        return $canConfirm ? __('Not saved yet. Press [Confirm] on the card.') : __('Not saved yet. Press a button on the card.');
    }

    private function open(GroupCard $card, OperationDraft $draft, Message $shown): Message
    {
        [$notice, $body] = $this->split($draft, $shown->text);
        $asksPhoto = $this->photos->isAsked($draft);
        $asked = $card->data[GroupCard::ASKED] ?? [];
        $field = $card->awaiting === null ? null : $this->drafts->field($draft, $card->awaiting);
        $isGuess = isset($card->data[GroupCard::GUESSED]);
        $toWrite = $field === null || isset($asked[Asked::SEARCH]) || isset($asked[Asked::SPLIT]) ? [] : $this->toWrite($draft, $field);
        $hasUnreadAmount = $this->messages->read((string) $draft->source_text)->hasUnreadAmount;
        if ($toWrite !== [] && (count($toWrite) > 1 || $isGuess || ($hasUnreadAmount && $field?->kind === FieldKind::Money))) {
            $body = __('Please write: :fields.', ['fields' => Arr::join($toWrite, __(', '), __(', and '))]);
        }

        if ($asksPhoto) {
            [$toWrite, $body] = [[], __('Is the photo you sent the receipt of this operation?')];
        }
        $known = ($field === null && ! $asksPhoto) || isset($asked[Asked::SPLIT]) ? [] : array_map(fn (array $line) => "{$line['label']}: {$line['value']}", $this->summary->lines($draft));
        $canAddReceipt = ! $asksPhoto && $draft->type !== null && $draft->state === DraftState::NeedsReview && $this->drafts->acceptsReceipts($draft) && ! $draft->attachments()->exists();

        return new Message(implode("\n\n", array_filter([
            $this->headline($draft),
            $isGuess && ($toWrite !== [] || $draft->type === null) ? $this->guess($draft) : null,
            $notice,
            implode("\n", $known),
            $body,
            $canAddReceipt ? __('To add a receipt, send the photo as a reply to this card.') : null,
        ])), $this->rows($card, $draft, $asksPhoto ? $this->photoRows($draft) : $shown->rows));
    }

    private function headline(OperationDraft $draft): string
    {
        $season = $draft->season === null || $draft->season->is_current ? '' : ' — '.$draft->season->name;

        return '⏳ '.($draft->type === null ? '' : DraftText::type($draft->type)."{$season} — ").__('Not saved yet');
    }

    private function guess(OperationDraft $draft): string
    {
        return match ($draft->type) {
            DraftType::CustomerPayment => __('It looks like you want to record a payment, but something is missing.'),
            DraftType::Reservation => __('It looks like you want to record a reservation, but something is missing.'),
            default => __('It looks like you want to record an operation, but I did not understand which kind.'),
        };
    }

    /**
     * Takes the name of the operation, which is in the first line already, out of what the dialog shows.
     *
     * @return array{string|null, string} what stands above it, and the rest
     */
    private function split(OperationDraft $draft, string $text): array
    {
        $type = preg_quote(DraftText::type($draft->type), '/');

        return preg_match("/^(?:(.*?)\n\n)?{$type}(?: — [^\n]*)?\n+(.*)$/su", $text, $m) === 1 ? [$m[1] === '' ? null : $m[1], $m[2]] : [null, $text];
    }

    /**
     * Everything still missing that has to be written. What is tapped is asked afterwards, one by one.
     *
     * @return list<string>
     */
    private function toWrite(OperationDraft $draft, DraftField $asked): array
    {
        $parts = [];
        foreach ($this->drafts->missing($draft) as $field) {
            $customer = $field->kind === FieldKind::Customer ? $draft->given()->customer($field->name) : null;
            array_push($parts, ...match (true) {
                $field->kind === FieldKind::Customer => match ($customer?->ask) {
                    null => [__('the name of the customer'), __('the mobile number')],
                    CustomerAnswer::ASK_PHONE => [__('the mobile number')],
                    CustomerAnswer::ASK_NAME => [__('the name of the customer')],
                    default => [], // chosen with a button
                },
                $field->kind === FieldKind::Money => [$this->messages->read((string) $draft->source_text)->hasUnreadAmount ? __('the amount in digits, such as 5000') : __('the amount')],
                $field->kind === FieldKind::Share => [__('the share, such as 1/4')],
                default => [],
            });
            if ($field->name === $asked->name && $parts === []) {
                return []; // what is asked now is chosen with a button
            }
        }

        return $parts;
    }

    /** @return list<list<Button>> */
    private function photoRows(OperationDraft $draft): array
    {
        return [
            [Button::draft(__('Yes, attach it'), DraftAction::HeldPhoto, $draft, self::YES), Button::draft(__('No'), DraftAction::HeldPhoto, $draft, self::NO)],
            [Button::draft(__('Cancel'), DraftAction::Cancel, $draft)],
        ];
    }

    /**
     * @param  list<list<Button>>  $shown  as in a private chat
     * @return list<list<Button>>
     */
    private function rows(GroupCard $card, OperationDraft $draft, array $shown): array
    {
        $private = Button::link($draft->type === null ? __('Continue in private') : __('Edit'), StartLink::open($draft->reference));
        $rows = [];
        $isLinked = false;
        foreach ($shown as $row) {
            $kept = [];
            foreach ($row as $button) {
                $press = CallbackData::decode($button->data);
                if ($press?->action === DraftAction::Edit || ($press?->action === DraftAction::Cancel && ! $isLinked)) {
                    $kept[] = $private;
                    $isLinked = true;
                }
                if ($press !== null && self::allows($press)) {
                    $kept[] = $button;
                }
            }
            $rows[] = array_values(array_filter($kept));
        }
        if (($card->data[GroupCard::GUESSED] ?? null) === $draft->version) {
            $rows[] = [Button::draft(__('Not an operation'), DraftAction::NotAnOperation, $draft)];
        }

        return array_values(array_filter($rows));
    }

    /** Someone made it an operation that is finished in the private chat. */
    private function continuedInPrivate(OperationDraft $draft): Message
    {
        $lines = array_map(fn (array $line) => "{$line['label']}: {$line['value']}", $this->summary->lines($draft));

        return new Message(implode("\n\n", array_filter([$this->headline($draft), implode("\n", $lines), __('This kind of operation is finished in the private chat.')])), [array_values(array_filter([
            Button::link(__('Continue in private'), StartLink::open($draft->reference)),
            Button::draft(__('Cancel'), DraftAction::Cancel, $draft),
        ]))]);
    }

    /** The notice of the saved operation, with the people who worked on it. */
    private function saved(OperationDraft $draft): Message
    {
        $operation = GroupCards::operationOf($draft);
        $notice = $operation === null ? null : NoticeMessage::notice($operation);
        if ($notice === null) {
            return new Message('✅ '.DraftText::type($draft->type).' — '.implode(' / ', array_column($draft->result['records'] ?? [], 'reference')));
        }
        $message = NoticeMessage::for($notice);
        $people = [__('Written by') => $draft->createdBy, __('Modified by') => $draft->updated_by_user_id === $draft->created_by_user_id ? null : $draft->updatedBy, __('Confirmed by') => $draft->confirmedBy];
        if (count(array_unique(array_filter(array_map(fn (?User $u) => $u?->id, $people)))) < 2) {
            return $message; // its last line names the only one
        }
        $lines = array_map(fn (string $label, ?User $u) => $u === null ? null : "{$label}: {$u->name}", array_keys($people), $people);

        return new Message($message->text."\n".implode("\n", array_filter($lines)), $message->rows);
    }
}
