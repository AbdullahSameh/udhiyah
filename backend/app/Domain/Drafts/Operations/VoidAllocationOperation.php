<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Shared\ActorContext;

class VoidAllocationOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [new DraftField('allocation', FieldKind::Allocation), self::reason()];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $allocation = $this->tools->allocations->void($actor, self::record($a, 'allocation', PaymentAllocation::class), (string) $a->text('reason'));

        return new Posted([$allocation->transaction]);
    }
}
