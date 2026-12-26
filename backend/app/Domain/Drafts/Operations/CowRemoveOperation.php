<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Farms\Cow;
use App\Domain\Shared\ActorContext;

class CowRemoveOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [new DraftField('cow', FieldKind::Cow), self::reason()];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        return new Posted([$this->tools->farms->removeCow($actor, self::record($a, 'cow', Cow::class), (string) $a->text('reason'))]);
    }
}
