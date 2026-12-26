<?php

declare(strict_types=1);

namespace App\Domain\Drafts;

use App\Domain\Audit\AuditService;
use App\Domain\Shared\Transactions;

/** Cancels operations that were opened and left without any answer (A-32). Anything with an answer, a message or a photo stays. */
final readonly class DraftSweeper
{
    private const int HOURS = 12;

    public function __construct(private DraftService $drafts, private AuditService $audit) {}

    /** @return int how many were cancelled */
    public function sweep(): int
    {
        $ids = OperationDraft::query()->unfinished()
            ->whereNull('source_text')->whereDoesntHave('attachments')
            ->where('created_at', '<=', now()->subHours(self::HOURS))
            ->orderBy('id')->pluck('id');

        return $ids->filter(fn (int $id): bool => $this->cancel($id))->count();
    }

    private function cancel(int $id): bool
    {
        return Transactions::run(function () use ($id): bool {
            $draft = OperationDraft::query()->lockForUpdate()->findOrFail($id);
            if (! $draft->isOpen() || ! $this->drafts->isEmpty($draft)) {
                return false; // someone answered just now
            }
            $draft->update(['state' => DraftState::Cancelled, 'cancelled_at' => now(), 'version' => $draft->version + 1]);
            $this->audit->recordSystem('draft.cancelled', 'operation_draft', $draft->id);

            return true;
        });
    }
}
