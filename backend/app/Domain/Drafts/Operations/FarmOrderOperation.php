<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Farms\Farm;
use App\Domain\Shared\ActorContext;

class FarmOrderOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [new DraftField('farm', FieldKind::Farm), new DraftField('count', FieldKind::Count, options: ['min' => 1]), self::notes()];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        return new Posted([$this->tools->farms->createOrder($actor, self::season($a), self::record($a, 'farm', Farm::class), self::need($a->int('count')), $a->text('notes'))]);
    }
}
