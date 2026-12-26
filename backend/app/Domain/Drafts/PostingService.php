<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

use App\Domain\Audit\AuditService;
use App\Domain\Drafts\Exceptions\DraftIncomplete;
use App\Domain\Drafts\Exceptions\DraftNotOpen;
use App\Domain\Drafts\Exceptions\StaleDraft;
use App\Domain\Finance\ReceiptService;
use App\Domain\Shared\ActorContext;
use App\Domain\Shared\Exceptions\StaleVersion;
use App\Domain\Shared\Transactions;
use Illuminate\Support\Facades\DB;

/** Saves a confirmed operation once. Whatever is refused leaves nothing behind, and the draft stays open. */
final readonly class PostingService
{
    public function __construct(private OperationRegistry $operations, private ReceiptService $receipts, private AuditService $audit) {}

    /** @param int $expectedVersion of the card the user confirmed */
    public function post(ActorContext $actor, int $draftId, int $expectedVersion): OperationDraft
    {
        $actor->assertActive();

        try {
            return Transactions::run(fn (): OperationDraft => $this->postLocked($actor, $draftId, $expectedVersion));
        } catch (StaleVersion $e) {
            throw new StaleDraft(previous: $e);
        }
    }

    /** The key under which the money of a draft is saved, for every retry. */
    public static function key(OperationDraft $draft): string
    {
        return "draft:{$draft->id}";
    }

    private function postLocked(ActorContext $actor, int $draftId, int $expectedVersion): OperationDraft
    {
        $draft = OperationDraft::query()->lockForUpdate()->findOrFail($draftId);
        if ($draft->state === DraftState::Posted) {
            return $draft; // a second tap, or someone else was faster
        }
        if (! $draft->isOpen()) {
            throw new DraftNotOpen;
        }
        if ($draft->version !== $expectedVersion) {
            throw new StaleDraft;
        }
        if ($draft->type === null || $draft->state !== DraftState::NeedsReview) {
            throw new DraftIncomplete;
        }

        $operation = $this->operations->for($draft->type);
        $given = $draft->given();
        $operation->lock($given);
        if ($operation->basis($given) !== $draft->basis) {
            throw new StaleDraft;
        }

        $actor = new ActorContext($actor->user, $actor->channel, $draft->id);
        $posted = $operation->post($actor, $draft, $given);
        $transaction = $posted->transaction();
        if ($transaction !== null && $operation->acceptsReceipts($given)) {
            foreach ($draft->attachments as $attachment) {
                $this->receipts->attachStored($actor, $transaction, $attachment, $draft->accepts(DraftWarning::ReceiptAlreadyUsed));
            }
        }

        $draft->update([
            'state' => DraftState::Posted,
            'result' => $posted->toResult(),
            'posted_at' => now(),
            'confirmed_by_user_id' => $actor->user->id,
        ]);
        $this->audit->record($actor, 'draft.posted', 'operation_draft', $draft->id, after: ['type' => $draft->type->value]);

        // Checks that wait for the COMMIT must fail here, where the refusal can still be shown.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        return $draft;
    }
}
