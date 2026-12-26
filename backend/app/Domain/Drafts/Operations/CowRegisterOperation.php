<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmService;
use App\Domain\Shared\ActorContext;

class CowRegisterOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [
            new DraftField('order', FieldKind::FarmOrder),
            new DraftField('tag', FieldKind::Text, false, ['max' => FarmService::MAX_TAG]),
            new DraftField('weight', FieldKind::Weight, false),
        ];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        return new Posted([$this->tools->farms->registerCow($actor, self::record($a, 'order', FarmOrder::class), $a->text('tag'), $a->weight('weight'))]);
    }
}
