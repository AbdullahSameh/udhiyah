<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

use App\Domain\Audit\AuditService;
use App\Domain\Drafts\Exceptions\DraftNotOpen;
use App\Domain\Drafts\Exceptions\InvalidAnswer;
use App\Domain\Drafts\Exceptions\StaleDraft;
use App\Domain\Finance\Attachment;
use App\Domain\Finance\ReceiptService;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonStatus;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\BusinessDate;
use App\Domain\Shared\Exceptions\SeasonClosed;
use App\Domain\Shared\Transactions;
use App\Support\Exceptions\UserFacingException;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Everything that happens to an operation before it is saved. Each change is made on the version the user was looking at (A-39). */
final readonly class DraftService
{
    /** Its answer is the season of the draft itself. */
    private const string SEASON = 'season';

    public function __construct(private OperationRegistry $operations, private FieldReader $reader, private AuditService $audit, private ReceiptService $receipts) {}

    /** @param array<string, mixed> $answers */
    public function open(ActorContext $actor, ?DraftType $type, array $answers = [], ?int $sourceUpdateId = null, ?string $sourceText = null): OperationDraft
    {
        $actor->assertActive();

        return Transactions::run(function () use ($actor, $type, $answers, $sourceUpdateId, $sourceText): OperationDraft {
            $draft = new OperationDraft([
                'type' => $type,
                'version' => 1,
                'channel' => $actor->channel,
                'source_update_id' => $sourceUpdateId,
                'source_text' => $sourceText,
                'accepted_warnings' => [],
                'receipt_missing' => false,
                'answers' => [],
                'created_by_user_id' => $actor->user->id,
                'updated_by_user_id' => $actor->user->id,
            ]);
            $draft->arrival_season_id = Season::query()->where('is_current', true)->value('id');
            $draft->season_id = $this->seasonFor($draft, $answers);
            $this->settle($draft, $this->apply($draft, $type === null ? [] : array_diff_key($answers, [self::SEASON => 1])));
            $draft->save();

            return $draft->refresh();
        });
    }

    /** More words for an operation whose kind isn't known yet. */
    public function addText(ActorContext $actor, OperationDraft $draft, string $text, int $expectedVersion): OperationDraft
    {
        return $this->change($actor, $draft, $expectedVersion, function (OperationDraft $draft) use ($text): void {
            $draft->type === null ?: throw new InvalidAnswer;
            $draft->source_text = trim("{$draft->source_text}\n{$text}");
        });
    }

    /** Deletes something that was never an operation, with its text and its photos. The log keeps only that it happened. */
    public function discard(ActorContext $actor, OperationDraft $draft, int $expectedVersion): void
    {
        $actor->assertActive();
        Transactions::run(function () use ($actor, $draft, $expectedVersion): void {
            $draft = OperationDraft::query()->lockForUpdate()->findOrFail($draft->id);
            if (! $draft->isOpen()) {
                throw new DraftNotOpen;
            }
            if ($draft->version !== $expectedVersion) {
                throw new StaleDraft;
            }
            $files = $draft->attachments;
            $draft->attachments()->detach();
            $draft->delete();
            $files->each(fn (Attachment $file) => $this->receipts->discard($actor, $file));
            $this->audit->record($actor, 'draft.discarded', 'operation_draft', $draft->id);
        });
    }

    /** Answers that also fit the new kind are kept. */
    public function chooseType(ActorContext $actor, OperationDraft $draft, DraftType $type, int $expectedVersion): OperationDraft
    {
        return $this->change($actor, $draft, $expectedVersion, function (OperationDraft $draft) use ($type): void {
            $draft->type = $type;
            $draft->accepted_warnings = [];
            $given = $draft->given();
            $customer = $given->value('payer') ?? $given->value('customer');
            $given = $customer === null ? $given : $given->with('payer', $customer)->with('customer', $customer);
            $draft->season_id ??= $this->seasonFor($draft, []);
            $this->settle($draft, new Answers($given->all(), $draft->season_id));
        });
    }

    /** @param array<string, mixed> $values by field name, in any order */
    public function answer(ActorContext $actor, OperationDraft $draft, array $values, int $expectedVersion): OperationDraft
    {
        return $this->change($actor, $draft, $expectedVersion, function (OperationDraft $draft) use ($values): void {
            if (isset($values[self::SEASON])) {
                $draft->season_id = $draft->season_id === null ? $this->openSeason($values[self::SEASON]) : throw new InvalidAnswer;
                unset($values[self::SEASON]);
            }
            $draft->accepted_warnings = []; // a new amount is a new question
            $this->settle($draft, $this->apply($draft, $values));
        });
    }

    public function addReceipt(ActorContext $actor, OperationDraft $draft, Attachment $attachment): OperationDraft
    {
        return $this->change($actor, $draft, null, function (OperationDraft $draft) use ($attachment): void {
            if (! $this->acceptsReceipts($draft)) {
                throw new InvalidAnswer;
            }
            $draft->attachments()->syncWithoutDetaching([$attachment->id]);
            $draft->receipt_missing = false;
            $draft->accepted_warnings = array_values(array_diff($draft->accepted_warnings, [DraftWarning::ReceiptAlreadyUsed->value]));
            $this->settle($draft, $draft->given());
        });
    }

    /** A receipt was sent, but it could not be fetched. */
    public function receiptLost(ActorContext $actor, OperationDraft $draft): OperationDraft
    {
        return $this->change($actor, $draft, null, function (OperationDraft $draft): void {
            $draft->receipt_missing = true;
            $this->settle($draft, $draft->given());
        });
    }

    public function continueWithoutReceipt(ActorContext $actor, OperationDraft $draft, int $expectedVersion): OperationDraft
    {
        return $this->change($actor, $draft, $expectedVersion, function (OperationDraft $draft): void {
            $draft->receipt_missing = false;
            $this->settle($draft, $draft->given());
        });
    }

    public function accept(ActorContext $actor, OperationDraft $draft, DraftWarning $warning, int $expectedVersion): OperationDraft
    {
        return $this->change($actor, $draft, $expectedVersion, function (OperationDraft $draft) use ($warning): void {
            $draft->accepted_warnings = array_values(array_unique([...$draft->accepted_warnings, $warning->value]));
        });
    }

    /** Looks at everything again: forgets what is no longer possible and works out what the card is based on now. */
    public function refresh(ActorContext $actor, OperationDraft $draft): OperationDraft
    {
        return $this->change($actor, $draft, null, function (OperationDraft $draft): void {
            $before = $draft->basis;
            $this->settle($draft, $draft->given());
            if ($draft->type !== null && $before !== null && $draft->basis !== $before) {
                $volatile = array_filter($this->fields($draft->type, $draft->given()), fn (DraftField $f) => $f->option('volatile') === true);
                $this->settle($draft, $draft->given()->without(...array_values(array_map(fn (DraftField $f) => $f->name, $volatile))));
            }
        });
    }

    public function cancel(ActorContext $actor, OperationDraft $draft, int $expectedVersion): OperationDraft
    {
        return $this->change($actor, $draft, $expectedVersion, function (OperationDraft $draft) use ($actor): void {
            $draft->state = DraftState::Cancelled;
            $draft->cancelled_at = now()->toImmutable();
            $draft->cancelled_by_user_id = $actor->user->id;
            $this->audit->record(new ActorContext($actor->user, $actor->channel, $draft->id), 'draft.cancelled', 'operation_draft', $draft->id);
        });
    }

    /**
     * Every field of the draft now, also the optional ones. The season comes first while it isn't known.
     *
     * @return list<DraftField>
     */
    public function fieldsOf(OperationDraft $draft): array
    {
        if ($draft->type === null) {
            return [];
        }
        $needsSeason = $draft->season_id === null && $this->operations->for($draft->type)->usesSeason();

        return [...($needsSeason ? [new DraftField(self::SEASON, FieldKind::Season)] : []), ...$this->fields($draft->type, $draft->given())];
    }

    /** @return list<DraftField> in the order they are asked */
    public function missing(OperationDraft $draft): array
    {
        $given = $draft->given();

        return array_values(array_filter($this->fieldsOf($draft), fn (DraftField $f) => $f->required && match ($f->kind) {
            FieldKind::File => ! $draft->exists || ! $draft->attachments()->exists(),
            FieldKind::Season => true,
            default => ! $given->has($f->name),
        }));
    }

    public function field(OperationDraft $draft, string $name): ?DraftField
    {
        return array_find($this->fieldsOf($draft), fn (DraftField $f) => $f->name === $name);
    }

    /** A correction in which everything is still as it was saved: what is wrong hasn't been said yet. */
    public function correctsNothing(OperationDraft $draft): bool
    {
        $given = $draft->given();
        if ($draft->type !== DraftType::Correction || ! $given->has('transaction')) {
            return false;
        }
        $saved = $this->valid($draft->type, new Answers(['transaction' => $given->value('transaction')], $given->seasonId));

        return array_all($this->fieldsOf($draft), fn (DraftField $f) => in_array($f->kind, [FieldKind::Transaction, FieldKind::Reason], true)
            || ($f->kind === FieldKind::Customer && $given->id($f->name) !== null && $given->id($f->name) === $saved->id($f->name))
            || self::isSame($given->value($f->name), $saved->value($f->name)));
    }

    public function acceptsReceipts(OperationDraft $draft): bool
    {
        return $draft->type === null || $this->operations->for($draft->type)->acceptsReceipts($draft->given());
    }

    /**
     * Operations somebody still has to finish, the oldest first. One that was only opened isn't among them.
     *
     * @param  (Closure(Builder<OperationDraft>): mixed)|null  $which
     * @return Collection<int, OperationDraft>
     */
    public function unfinished(?Closure $which = null): Collection
    {
        return OperationDraft::query()->unfinished()->when($which !== null, $which)->with('createdBy')
            ->orderBy('created_at')->orderBy('id')->get()
            ->reject(fn (OperationDraft $draft) => $this->isEmpty($draft))->values();
    }

    /** Holds no message, no photo and no answer: all there is was filled in by itself. */
    public function isEmpty(OperationDraft $draft): bool
    {
        if ($draft->source_text !== null || $draft->attachments()->exists()) {
            return false;
        }
        $byItself = $draft->type === null ? [] : $this->valid($draft->type, new Answers([], $draft->season_id))->all();
        if (isset($byItself['date'])) {
            $byItself['date'] = BusinessDate::of($draft->created_at)->toDateString();
        }

        return array_all($draft->answers, fn (mixed $answer, string $field) => array_key_exists($field, $byItself) && self::isSame($answer, $byItself[$field]));
    }

    /** @param Closure(OperationDraft): void $do gets the draft as it is now, locked */
    private function change(ActorContext $actor, OperationDraft $draft, ?int $expectedVersion, Closure $do): OperationDraft
    {
        $actor->assertActive();

        return Transactions::run(function () use ($actor, $draft, $expectedVersion, $do): OperationDraft {
            $draft = OperationDraft::query()->lockForUpdate()->findOrFail($draft->id);
            if (! $draft->isOpen()) {
                throw new DraftNotOpen;
            }
            if ($expectedVersion !== null && $draft->version !== $expectedVersion) {
                throw new StaleDraft;
            }
            $do($draft);
            $draft->version++;
            $draft->updated_by_user_id = $actor->user->id;
            $draft->save();

            return $draft;
        });
    }

    /**
     * Reads new answers in the order of the fields: later ones may depend on earlier ones.
     *
     * @param  array<string, mixed>  $values
     */
    private function apply(OperationDraft $draft, array $values): Answers
    {
        $given = $draft->given();
        while ($values !== []) {
            $field = $draft->type === null ? null : array_find($this->fields($draft->type, $given), fn (DraftField $f) => array_key_exists($f->name, $values));
            if ($field === null) {
                throw new InvalidAnswer;
            }
            $new = $this->reader->read($field, $values[$field->name], $given);
            unset($values[$field->name]);
            if (! self::isSame($given->value($field->name), $new)) {
                $dependents = array_filter($this->fields($draft->type, $given), fn (DraftField $f) => in_array($field->name, (array) $f->option('after'), true));
                $given = $given->without(...array_values(array_map(fn (DraftField $f) => $f->name, $dependents)));
            }
            $given = $given->with($field->name, $new);
        }

        return $given;
    }

    /** The database keeps the keys of an array in its own order. */
    private static function isSame(mixed $a, mixed $b): bool
    {
        return is_array($a) && is_array($b) ? $a == $b : $a === $b;
    }

    /** Keeps the answers that are still valid, fills in what follows by itself, and says whether anything is missing. */
    private function settle(OperationDraft $draft, Answers $given): void
    {
        if ($draft->type === null) {
            $draft->state = DraftState::Pending;

            return;
        }
        $given = $this->valid($draft->type, $given);
        $draft->answers = $given->all();
        $isComplete = ! $draft->receipt_missing && $this->missing($draft) === [];
        $draft->state = $isComplete ? DraftState::NeedsReview : DraftState::Pending;
        $draft->basis = $isComplete ? $this->operations->for($draft->type)->basis($given) : null;
    }

    private function valid(DraftType $type, Answers $given): Answers
    {
        $kept = new Answers([], $given->seasonId);
        $seen = [];
        while (($field = array_find($this->fields($type, $kept), fn (DraftField $f) => ! in_array($f->name, $seen, true))) !== null) {
            $seen[] = $field->name;
            foreach ([fn () => $given->all(), fn () => $this->operations->for($type)->prefill($kept)] as $source) {
                $values = $source();
                if (! array_key_exists($field->name, $values)) {
                    continue;
                }
                try {
                    $kept = $kept->with($field->name, $this->reader->read($field, $values[$field->name], $kept));
                    break;
                } catch (UserFacingException) {
                    // Not possible (any more): it is asked again.
                }
            }
        }

        return $kept;
    }

    /** @return list<DraftField> */
    private function fields(DraftType $type, Answers $given): array
    {
        return $this->operations->for($type)->fields($given);
    }

    /** @param array<string, mixed> $answers */
    private function seasonFor(OperationDraft $draft, array $answers): ?int
    {
        $operation = $draft->type === null ? null : $this->operations->for($draft->type);
        if ($operation === null || ! $operation->usesSeason()) {
            return null;
        }
        if (isset($answers[self::SEASON])) {
            return $this->openSeason($answers[self::SEASON]);
        }
        $ofRecord = $operation->seasonOf(new Answers($answers));
        if ($ofRecord !== null) {
            return Season::query()->findOrFail($ofRecord)->isOpen() ? $ofRecord : throw new SeasonClosed;
        }

        // The season it arrived in, also when another one is current by now. When that one is closed, it is asked.
        return Season::query()->whereKey($draft->arrival_season_id)->where('status', SeasonStatus::Open)->value('id');
    }

    private function openSeason(mixed $id): int
    {
        return $this->reader->read(new DraftField(self::SEASON, FieldKind::Season), $id, new Answers);
    }
}
