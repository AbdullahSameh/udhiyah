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

class FarmOrderCountOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [new DraftField('order', FieldKind::FarmOrder), new DraftField('count', FieldKind::Count), self::reason()];
    }

    public function lock(Answers $a): void
    {
        parent::lock($a);
        self::lockRow($a->record('order', FarmOrder::class));
    }

    public function basis(Answers $a): ?string
    {
        return self::versionOf($a->record('order', FarmOrder::class));
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        return new Posted([$this->tools->farms->amendCount($actor, self::record($a, 'order', FarmOrder::class), self::need($a->int('count')), (string) $a->text('reason'))]);
    }
}
