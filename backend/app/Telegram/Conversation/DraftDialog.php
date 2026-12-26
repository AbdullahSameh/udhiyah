<?php

declare(strict_types=1);

namespace App\Telegram\Conversation;

use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftService;
use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\DraftWarning;
use App\Domain\Drafts\Exceptions\CustomerNowRegistered;
use App\Domain\Drafts\Exceptions\InvalidAnswer;
use App\Domain\Drafts\Exceptions\StaleDraft;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\Intake\IntakeService;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\PostingService;
use App\Domain\Finance\Exceptions\PossibleDuplicate;
use App\Domain\Finance\Exceptions\ReceiptAlreadyUsed;
use App\Domain\Shared\ActorContext;
use App\Models\User;
use App\Support\Exceptions\UserFacingException;
use App\Support\Money;
use App\Telegram\Screens\Message;

/** Takes one operation from its first question to [Confirm]. Every step returns the message to show next. */
final readonly class DraftDialog
{
    public function __construct(
        private DraftService $drafts,
        private PostingService $posting,
        private IntakeService $intake,
        private Wizard $wizard,
        private SplitEditor $split,
        private ReviewCard $card,
        private AnswerReader $reader,
        private Sessions $sessions,
    ) {}

    /** The next question, or the card when nothing is missing. */
    public function show(User $user, OperationDraft $draft, ?string $notice = null): Message
    {
        if (! $draft->isOpen()) {
            $message = $draft->state === DraftState::Posted ? $this->card->saved($draft, $user) : $this->card->cancelled();

            return $notice === null ? $message : $message->above($notice);
        }
        if ($draft->type === null) {
            $this->sessions->focus($user, $draft);

            return $notice === null ? $this->wizard->kinds($draft) : $this->wizard->kinds($draft)->above($notice);
        }
        $field = $this->drafts->missing($draft)[0] ?? null;
        if ($field !== null) {
            return $this->ask($user, $draft, $field, notice: $notice);
        }
        $this->sessions->focus($user, $draft);

        return $this->card->for($draft, $notice);
    }

    /** @param array<string, mixed> $answers */
    public function start(User $user, DraftType $type, array $answers): Message
    {
        $open = $this->sessions->of($user)?->openDraft();
        // The second tap of a double tap.
        if ($open !== null && $open->version === 1 && $open->type === $type && $open->created_by_user_id === $user->id && array_all(array_keys($answers), fn (string $name) => $open->given()->knows($name))
            && $open->created_at->greaterThan(now()->subSeconds(10))) {
            return $this->show($user, $open);
        }

        return $this->show($user, $this->drafts->open(ActorContext::telegram($user), $type, $answers));
    }

    public function press(User $user, CallbackData $press): Message
    {
        $draft = OperationDraft::query()->findOrFail($press->id);
        if (! $draft->isOpen()) {
            $phone = $press->action === DraftAction::AddPhone ? ($this->card->newPhones($draft)[(int) $press->argument] ?? null) : null;

            return $phone === null ? $this->show($user, $draft)
                : $this->start($user, DraftType::CustomerAddPhone, ['customer' => $this->card->customer($draft)?->id, 'phone' => $phone]);
        }
        if ($press->version !== $draft->version) {
            return $this->show($user, $draft, __('This message is old. This is how the operation looks now.'));
        }

        try {
            return $this->act($user, $draft, $press);
        } catch (UserFacingException $e) {
            return $this->show($user, $draft->refresh(), $e->userMessage());
        }
    }

    /** A typed answer to the question in the session. */
    public function type(User $user, TelegramSession $session, OperationDraft $draft, string $text): Message
    {
        $field = $this->drafts->field($draft, (string) $session->awaiting);
        if ($field === null || $session->data[Sessions::VERSION] !== $draft->version) {
            return $this->show($user, $draft, (new StaleDraft)->userMessage());
        }
        $split = $session->data[Sessions::SPLIT] ?? null;

        try {
            if ($split !== null) {
                return $this->typeInSplit($user, $draft, $field, $split, $text);
            }
            $typed = $this->reader->typed($field, $text, $draft->given());

            return $typed->search !== null
                ? $this->ask($user, $draft, $field, search: $typed->search)
                : $this->show($user, $this->drafts->answer(ActorContext::telegram($user), $draft, [$field->name => $typed->value], $draft->version));
        } catch (UserFacingException $e) {
            return $split === null
                ? $this->ask($user, $draft, $field, notice: $e->userMessage())
                : $this->showSplit($user, $draft, $field, $split)->above($e->userMessage());
        }
    }

    public function ask(User $user, OperationDraft $draft, DraftField $field, int $page = 0, ?string $search = null, ?string $notice = null): Message
    {
        $this->sessions->expect($user, $draft, $field->name, $search === null ? [] : [Sessions::SEARCH => $search]);
        $question = $this->wizard->question($draft, $field, $page, $search);

        return $notice === null ? $question : $question->above($notice);
    }

    /** Words that can hold an amount or a name, so only a full message counts as a new operation. */
    public function isFreeText(OperationDraft $draft, string $field): bool
    {
        return in_array($this->drafts->field($draft, $field)?->kind, [FieldKind::Text, FieldKind::Reason, FieldKind::Name, FieldKind::FarmOwner], true);
    }

    private function act(User $user, OperationDraft $draft, CallbackData $press): Message
    {
        $actor = ActorContext::telegram($user);
        $session = $this->sessions->of($user);
        $data = $session !== null && $session->draft_id === $draft->id ? $session->data : [];
        [$name, $value] = array_pad(explode(':', $press->argument, 2), 2, '');
        $field = fn (): DraftField => $this->drafts->field($draft, $name) ?? throw new InvalidAnswer;

        return match ($press->action) {
            DraftAction::Answer => $this->show($user, $this->drafts->answer($actor, $draft, [$name => $this->reader->pressed($field(), $value, $draft->given(), $data[Sessions::SEARCH] ?? null)], $draft->version)),
            DraftAction::Ask => $this->ask($user, $draft, $field()),
            DraftAction::Page => isset($data[Sessions::SPLIT])
                ? $this->showSplit($user, $draft, $field(), $data[Sessions::SPLIT], min((int) $value, 9999), $data[Sessions::SEARCH] ?? null)
                : $this->ask($user, $draft, $field(), min((int) $value, 9999), $data[Sessions::SEARCH] ?? null),
            DraftAction::Edit => $this->wizard->fields($draft),
            DraftAction::Confirm => $this->confirm($user, $draft),
            DraftAction::Accept => $this->confirm($user, $this->drafts->accept($actor, $draft, DraftWarning::tryFrom($press->argument) ?? throw new InvalidAnswer, $draft->version)),
            DraftAction::Cancel => $this->cancel($user, $draft),
            DraftAction::Kind => $this->chooseType($user, $draft, DraftType::tryFrom($press->argument) ?? throw new InvalidAnswer),
            DraftAction::OtherKind => $this->otherKind($user, $draft),
            DraftAction::WithoutReceipt => $this->show($user, $this->drafts->continueWithoutReceipt($actor, $draft, $draft->version)),
            DraftAction::Split => $this->pressInSplit($user, $draft, $data[Sessions::SPLIT] ?? null, $press->argument),
            default => $this->show($user, $draft),
        };
    }

    private function otherKind(User $user, OperationDraft $draft): Message
    {
        $this->sessions->focus($user, $draft); // the question before it is no longer asked

        return $this->wizard->kinds($draft);
    }

    private function confirm(User $user, OperationDraft $draft): Message
    {
        $actor = ActorContext::telegram($user);
        try {
            $posted = $this->posting->post($actor, $draft->id, $draft->version);
            $this->sessions->focus($user, null);

            return $this->card->saved($posted, $user);
        } catch (PossibleDuplicate $e) {
            return $this->card->warning($draft, DraftWarning::PossibleDuplicate, $e->userMessage());
        } catch (ReceiptAlreadyUsed $e) {
            return $this->card->warning($draft, DraftWarning::ReceiptAlreadyUsed, $e->userMessage());
        } catch (StaleDraft|CustomerNowRegistered $e) {
            return $this->show($user, $this->drafts->refresh($actor, $draft), $e->userMessage());
        } catch (UserFacingException $e) {
            return $this->show($user, $draft->refresh(), $e->userMessage());
        }
    }

    private function cancel(User $user, OperationDraft $draft): Message
    {
        $this->drafts->cancel(ActorContext::telegram($user), $draft, $draft->version);
        $this->sessions->focus($user, null);

        return $this->card->cancelled();
    }

    private function chooseType(User $user, OperationDraft $draft, DraftType $type): Message
    {
        $read = $this->intake->chooseType(ActorContext::telegram($user), $draft, $type, $draft->version);

        return $this->show($user, $read->draft, self::problems($read->problems));
    }

    /** @param list<UserFacingException> $problems */
    public static function problems(array $problems): ?string
    {
        return $problems === [] ? null : implode("\n", array_map(fn (UserFacingException $e) => $e->userMessage(), $problems));
    }

    /** @param array{lines: list<array<string, int>>, target: string|null}|null $state */
    private function pressInSplit(User $user, OperationDraft $draft, ?array $state, string $argument): Message
    {
        $field = $this->drafts->field($draft, 'lines') ?? throw new InvalidAnswer;
        if ($argument === SplitEditor::START) {
            return $this->showSplit($user, $draft, $field, SplitEditor::NEW);
        }
        if ($state === null) {
            return $this->ask($user, $draft, $field); // forgotten after an hour: start again
        }

        return match (true) {
            $argument === SplitEditor::REST => $this->addToSplit($user, $draft, $field, $state, null),
            $argument === SplitEditor::DONE => $this->finishSplit($user, $draft, $state),
            str_starts_with($argument, SplitEditor::CHOOSE) => $this->showSplit($user, $draft, $field, [...$state, 'target' => substr($argument, strlen(SplitEditor::CHOOSE))]),
            default => throw new InvalidAnswer,
        };
    }

    /** @param array{lines: list<array<string, int>>, target: string|null} $state */
    private function typeInSplit(User $user, OperationDraft $draft, DraftField $field, array $state, string $text): Message
    {
        if ($state['target'] !== null) {
            $amount = $this->reader->typed(new DraftField('amount', FieldKind::Money), $text, $draft->given())->value;

            return $this->addToSplit($user, $draft, $field, $state, Money::parsePositive((string) $amount));
        }
        $typed = $this->reader->typedTarget($field, $text, $draft->given());
        if ($typed->search !== null) {
            return $this->showSplit($user, $draft, $field, $state, 0, $typed->search);
        }

        return $this->showSplit($user, $draft, $field, [...$state, 'target' => AnswerReader::targetCode($typed->value)]);
    }

    /** @param array{lines: list<array<string, int>>, target: string|null} $state */
    private function addToSplit(User $user, OperationDraft $draft, DraftField $field, array $state, ?Money $amount): Message
    {
        $state = $this->split->add($draft, $state, $amount);

        return SplitEditor::left($draft, $state)->isZero() ? $this->finishSplit($user, $draft, $state) : $this->showSplit($user, $draft, $field, $state);
    }

    /** @param array{lines: list<array<string, int>>, target: string|null} $state */
    private function finishSplit(User $user, OperationDraft $draft, array $state): Message
    {
        return $this->show($user, $this->drafts->answer(ActorContext::telegram($user), $draft, ['lines' => $state['lines']], $draft->version));
    }

    /** @param array{lines: list<array<string, int>>, target: string|null} $state */
    private function showSplit(User $user, OperationDraft $draft, DraftField $field, array $state, int $page = 0, ?string $search = null): Message
    {
        $this->sessions->expect($user, $draft, $field->name, [Sessions::SPLIT => $state, ...($search === null ? [] : [Sessions::SEARCH => $search])]);

        return $this->split->message($draft, $field, $state, $page, $search);
    }
}
