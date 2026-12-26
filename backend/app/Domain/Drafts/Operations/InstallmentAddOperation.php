<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Farms\FarmOrder;
use App\Domain\Shared\ActorContext;

class InstallmentAddOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [new DraftField('order', FieldKind::FarmOrder), ...self::installmentFields()];
    }

    /** @return list<DraftField> */
    public static function installmentFields(): array
    {
        return [
            new DraftField('due_on', FieldKind::Date, false, ['future' => true, 'volatile' => true]),
            new DraftField('amount', FieldKind::Money, false, ['volatile' => true]),
            new DraftField('notes', FieldKind::Text, false, ['volatile' => true]),
        ];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $order = self::record($a, 'order', FarmOrder::class);
        $this->tools->farms->addInstallment($actor, $order, $a->date('due_on'), $a->money('amount'), $a->text('notes'));

        return new Posted([$order]);
    }
}
