<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Drafts\PostingService;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Shared\ActorContext;

class ReversalOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [new DraftField('transaction', FieldKind::Transaction, options: ['reversible' => true]), self::reason()];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $tx = self::record($a, 'transaction', FinancialTransaction::class);

        return new Posted([$this->tools->corrections->reverse($actor, $tx, (string) $a->text('reason'), PostingService::key($draft)), $tx]);
    }
}
