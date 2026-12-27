<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Customers\Customer;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\Exceptions\InvalidAnswer;
use App\Domain\Drafts\Exceptions\StaleDraft;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\Intake\IntakeService;
use App\Domain\Drafts\Intake\MessageReader;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Farms\Cow;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupMember;
use App\Domain\Reservations\Reservation;
use App\Domain\Shared\ActorContext;
use App\Domain\Users\UserService;
use App\Models\User;
use App\Presentation\DraftText;
use App\Presentation\Show;
use App\Support\Exceptions\UserFacingException;
use App\Telegram\Screens\Button;
use App\Telegram\Screens\Message;
use App\Telegram\Screens\ScreenCode;
use App\Telegram\Screens\ScreenRegistry;
use Illuminate\Database\Eloquent\Model;

/** Decides whether a message is a command, an answer, a new operation or someone to look up. */
final readonly class Conversation
{
    /** On a start button: the operation is about the text that was just looked up. */
    private const string SAID = 'said';

    public function __construct(
        private DraftDialog $dialog,
        private Sessions $sessions,
        private ScreenRegistry $screens,
        private MessageReader $messages,
        private IntakeService $intake,
        private UserService $users,
        private DraftService $drafts,
    ) {}

    /** Null when the button isn't one of ours. */
    public function press(User $user, string $data): ?Message
    {
        $press = CallbackData::decode($data);

        return match ($press?->kind) {
            null => null,
            CallbackKind::Draft => OperationDraft::query()->whereKey($press->id)->exists() ? $this->dialog->press($user, $press) : null,
            CallbackKind::Screen => $press->screen === null ? null : $this->screens->show($user, $press->screen, $press->id, $press->page),
            CallbackKind::Start => $press->type === null ? null : $this->start($user, $press->type, $press),
            CallbackKind::Language => $this->language($user, $press->argument),
        };
    }

    public function say(User $user, string $text, int $updateId): Message
    {
        if (preg_match('/^\/(\w+)(?:@\w+)?(?:\s+(\S+))?/', $text, $m) === 1) {
            return $this->command($user, $m[1], $m[2] ?? '');
        }
        $session = $this->sessions->of($user);
        $draft = $session?->openDraft();
        $facts = $this->messages->read($text);

        if ($session !== null && $draft !== null && $session->awaiting !== null) {
            // A reference is no file: whoever types one wants to see the record.
            $record = $this->drafts->field($draft, $session->awaiting)?->kind === FieldKind::File ? $this->findByReference($user, $text) : null;
            if ($record !== null) {
                $this->sessions->focus($user, null);

                return $record;
            }
            if (! $facts->isClearlyNew($this->dialog->isFreeText($draft, $session->awaiting))) {
                return $this->dialog->type($user, $session, $draft, $text);
            }

            return $this->open($user, $text, $updateId, waiting: $draft);
        }

        return $this->findByReference($user, $text) ?? ($facts->isOperation() ? $this->open($user, $text, $updateId) : $this->find($user, $text));
    }

    /**
     * A photo or PDF belongs to the operation on the screen, unless its text is an operation of its own (A-31).
     *
     * @param  string|null  $path  null: Telegram did not deliver it, or it is too big to fetch
     */
    public function photo(User $user, string $caption, int $updateId, ?string $path, bool $isTooBig = false): Message
    {
        $actor = ActorContext::telegram($user);
        $session = $this->sessions->of($user);
        $draft = $session?->openDraft();
        $facts = $this->messages->read($caption);
        $isNew = $session?->awaiting !== null && $draft !== null
            ? $facts->isClearlyNew($this->dialog->isFreeText($draft, $session->awaiting))
            : $facts->isOperation();

        $file = ReceivedFile::take($actor, $path, $isTooBig);
        [$receipt, $notice] = [$file->attachment, $file->problem];
        if ($file->isRefused && ! $isNew) {
            return new Message((string) $notice, [[Button::menu()]]);
        }
        if ($session === null || $draft === null || $isNew || ! $this->drafts->acceptsReceipts($draft)) {
            $read = $this->intake->open($actor, $caption, sourceUpdateId: $updateId, receipt: $receipt, receiptLost: $receipt === null);

            return $this->withWaiting($this->dialog->show($user, $read->draft, self::notices($notice, DraftDialog::problems($read->problems))), $draft);
        }

        $draft = $receipt === null ? $this->drafts->receiptLost($actor, $draft) : $this->drafts->addReceipt($actor, $draft, $receipt);
        if ($caption === '' || $session->awaiting === null || $this->drafts->field($draft, $session->awaiting)?->kind === FieldKind::File) {
            return $this->dialog->show($user, $draft, $notice);
        }
        // The text under the photo answers the question that was asked.
        $this->sessions->expect($user, $draft, $session->awaiting, $session->data);
        $message = $this->dialog->type($user, $this->sessions->of($user) ?? $session, $draft, $caption);

        // The caption was no answer: without this it looks as if the photo was refused.
        $notice ??= $draft->fresh()?->version === $draft->version ? __('The photo was added.') : null;

        return $notice === null ? $message : $message->above($notice);
    }

    private static function notices(?string ...$notices): ?string
    {
        return implode("\n", array_filter($notices)) ?: null;
    }

    private function command(User $user, string $command, string $argument): Message
    {
        $this->sessions->focus($user, null); // whatever was asked stays in the unfinished operations
        $opened = $command === 'start' ? $this->follow($user, $argument) : null;

        return $opened ?? $this->screens->show($user, match ($command) {
            'language' => ScreenCode::Language,
            'pending' => ScreenCode::Pending,
            'reports' => ScreenCode::Reports,
            default => ScreenCode::Menu,
        });
    }

    /** What a link of the bot points to. */
    private function follow(User $user, string $payload): ?Message
    {
        $link = StartLink::read($payload);
        if ($link?->isPending === true) {
            return $this->screens->show($user, ScreenCode::Pending);
        }
        if ($link?->type === null) {
            return $link?->reference === null ? null : $this->findByReference($user, $link->reference);
        }
        $transaction = $link->reference === null ? null : FinancialTransaction::findByReference($link->reference);
        if ($link->reference !== null && $transaction === null) {
            return null;
        }

        return $this->start($user, $link->type, CallbackData::start($link->type, $transaction === null ? '' : 'transaction', $transaction->id ?? ''));
    }

    private function language(User $user, string $locale): Message
    {
        $this->users->setLocale(ActorContext::telegram($user), $user, $locale);
        app()->setLocale($locale); // for this answer; the handler puts it back

        return $this->screens->show($user, ScreenCode::Menu);
    }

    private function start(User $user, DraftType $type, CallbackData $press): Message
    {
        try {
            if ($press->field === self::SAID) {
                $session = $this->sessions->of($user);
                $open = $session?->openDraft();
                // The second tap of a double tap.
                if ($open !== null && $open->type === $type && $open->source_text !== null && $open->created_by_user_id === $user->id && $open->created_at->greaterThan(now()->subSeconds(10))) {
                    return $this->dialog->show($user, $open);
                }
                $text = $session->data[Asked::SEARCH] ?? throw new StaleDraft;
                $read = $this->intake->open(ActorContext::telegram($user), $text, $type);

                return $this->dialog->show($user, $read->draft, DraftDialog::problems($read->problems));
            }

            return $this->dialog->start($user, $type, $this->startAnswers($type, $press->field, $press->argument));
        } catch (UserFacingException $e) {
            return new Message($e->userMessage(), [[Button::menu()]]);
        }
    }

    /** @return array<string, mixed> */
    private function startAnswers(DraftType $type, string $field, string $value): array
    {
        if ($field === '' || $value === '') {
            return [];
        }
        $answer = ctype_digit($value) ? (int) $value : AnswerReader::targetOf($value);

        // Some answers say more than one thing, and the fields before them must be answered first.
        return match (true) {
            $type === DraftType::CustomerPayment && isset($answer['reservation']) => [
                'payer' => (Reservation::query()->find($answer['reservation']) ?? throw new InvalidAnswer)->customer_id, 'lines' => [[...$answer, 'amount' => null]],
            ],
            $type === DraftType::FarmPayment && isset($answer['order']) => [
                'farm' => (FarmOrder::query()->find($answer['order']) ?? throw new InvalidAnswer)->farm_id, 'lines' => [[...$answer, 'amount' => null]],
            ],
            $type === DraftType::Refund && $field === 'credit' => ['customer' => $answer, 'reservation' => 0],
            $field === 'member' => ['group' => (GroupMember::query()->find($answer) ?? throw new InvalidAnswer)->group_id, 'member' => $answer],
            default => [$field => $answer],
        };
    }

    /** Opens a card for what the message says, or asks what it is (A-29). */
    private function open(User $user, string $text, int $updateId, ?OperationDraft $waiting = null): Message
    {
        $read = $this->intake->open(ActorContext::telegram($user), $text, sourceUpdateId: $updateId);
        $message = $this->dialog->show($user, $read->draft, DraftDialog::problems($read->problems));

        return $this->withWaiting($message, $waiting);
    }

    private function withWaiting(Message $message, ?OperationDraft $waiting): Message
    {
        return $waiting === null ? $message : new Message(
            __('This is a new operation. The one before it is waiting in the unfinished operations.')."\n\n".$message->text,
            [...$message->rows, [Button::draft(__('Back to the one before'), DraftAction::View, $waiting)]],
        );
    }

    private function findByReference(User $user, string $text): ?Message
    {
        foreach ([Customer::class, Reservation::class, FinancialTransaction::class, CowGroup::class, FarmOrder::class, Cow::class] as $model) {
            $record = $model::findByReference($text);
            if ($record !== null) {
                return $this->show($user, $record);
            }
        }
        $draft = OperationDraft::findByReference($text);

        return $draft === null ? null : $this->dialog->show($user, $draft);
    }

    /** A phone number or a name. */
    private function find(User $user, string $text): Message
    {
        $facts = $this->messages->read($text);
        // A name with a number looks up the number: a name may be written in many ways.
        $search = $facts->phones[0] ?? $text;
        if (count($facts->phones) > 1 || trim($text) === '') {
            $search = $text;
        }
        $customers = Customer::query()->matching($search)->limit(2)->get();
        if ($customers->count() === 1) {
            return $this->show($user, $customers->firstOrFail());
        }
        $this->sessions->remember($user, $customers->isEmpty() ? $text : $search);
        if ($customers->isNotEmpty()) {
            return $this->screens->show($user, ScreenCode::Search);
        }
        $start = fn (DraftType $type) => Button::start(DraftText::type($type), $type, self::SAID, 1);

        return new Message(__('Nobody was found for: :text', ['text' => Show::join(mb_substr($text, 0, 100))]), [
            [$start(DraftType::CustomerPayment), $start(DraftType::Reservation)],
            [$start(DraftType::CustomerCreate), Button::menu()],
        ]);
    }

    private function show(User $user, Model $record): Message
    {
        $this->sessions->focus($user, null);

        return $this->screens->show($user, ScreenCode::forRecord($record) ?? ScreenCode::Menu, (int) $record->getKey());
    }
}
