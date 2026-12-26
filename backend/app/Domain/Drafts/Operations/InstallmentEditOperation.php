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

class InstallmentEditOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [new DraftField('installment', FieldKind::Installment), ...InstallmentAddOperation::installmentFields()];
    }

    public function prefill(Answers $a): array
    {
        $now = $a->record('installment', FarmInstallment::class);

        return $now === null ? [] : ['due_on' => $now->due_on?->toDateString(), 'amount' => $now->planned_amount?->piasters, 'notes' => $now->notes];
    }

    public function lock(Answers $a): void
    {
        parent::lock($a);
        self::lockRow($a->record('installment', FarmInstallment::class)?->order);
    }

    public function basis(Answers $a): string
    {
        return self::fingerprint($this->prefill($a));
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $installment = self::record($a, 'installment', FarmInstallment::class);
        $this->tools->farms->updateInstallment($actor, $installment, $a->date('due_on'), $a->money('amount'), $a->text('notes'));

        return new Posted([$installment->order]);
    }
}
