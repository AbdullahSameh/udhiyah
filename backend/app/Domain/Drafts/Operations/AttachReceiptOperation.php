<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Shared\ActorContext;

/** PostingService links the files of every draft to its transaction, so there is nothing else to save. */
class AttachReceiptOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [new DraftField('transaction', FieldKind::Transaction), new DraftField('file', FieldKind::File)];
    }

    public function acceptsReceipts(Answers $a): bool
    {
        return true;
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        return new Posted([self::record($a, 'transaction', FinancialTransaction::class)]);
    }
}
