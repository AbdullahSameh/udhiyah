<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

use App\Domain\Shared\ActorContext;

/** The questions of one kind of operation, and the domain service that saves the answers. It has no business rules of its own. */
interface DraftOperation
{
    /**
     * In the order they are asked. They may depend on the answers given so far.
     *
     * @return list<DraftField>
     */
    public function fields(Answers $answers): array;

    /**
     * Values for fields nobody has answered yet. One that isn't possible is left out.
     *
     * @return array<string, mixed>
     */
    public function prefill(Answers $answers): array;

    public function usesSeason(): bool;

    /** The season of the record it is about, if it is about one. */
    public function seasonOf(Answers $answers): ?int;

    /** Locks the season, then the rows basis() reads. Throws SeasonClosed. */
    public function lock(Answers $answers): void;

    /** What the card was based on besides the answers. When it differs at confirmation, the card is shown again. */
    public function basis(Answers $answers): ?string;

    /** Files of the draft are linked to the transaction it saves. */
    public function acceptsReceipts(Answers $answers): bool;

    /** Runs inside the transaction of PostingService, after lock(). */
    public function post(ActorContext $actor, OperationDraft $draft, Answers $answers): Posted;
}
