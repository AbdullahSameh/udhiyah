<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Farms\FarmInstallment;
use App\Domain\Shared\ActorContext;

class InstallmentRemoveOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [new DraftField('installment', FieldKind::Installment)];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $installment = self::record($a, 'installment', FarmInstallment::class);
        $order = $installment->order;
        $this->tools->farms->removeInstallment($actor, $installment);

        return new Posted([$order]);
    }
}
