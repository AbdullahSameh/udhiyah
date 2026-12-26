<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Finance\AllocationLine;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Shared\ActorContext;

class AllocateOperation extends Operation
{
    public function fields(Answers $a): array
    {
        $tx = $a->record('transaction', FinancialTransaction::class);

        return [
            new DraftField('transaction', FieldKind::Transaction, options: ['allocatable' => true]),
            new DraftField('target', FieldKind::Target, options: $tx?->farm_id === null ? ['first' => $tx?->customer_id] : ['farm' => $tx->farm_id]),
            new DraftField('amount', FieldKind::Money),
        ];
    }

    public function prefill(Answers $a): array
    {
        $tx = $a->record('transaction', FinancialTransaction::class);

        return $tx === null ? [] : ['amount' => $tx->unallocated()->piasters];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $tx = self::record($a, 'transaction', FinancialTransaction::class);
        $this->tools->allocations->allocate($actor, $tx, new AllocationLine(self::need($a->target('target')), self::need($a->money('amount'))));

        return new Posted([$tx]);
    }
}
