<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftWarning;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Drafts\PostingService;
use App\Domain\Finance\OtherOutflowData;
use App\Domain\Shared\ActorContext;

class OtherOutflowOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [
            new DraftField('category', FieldKind::Category),
            ...self::movementFields(),
            new DraftField('purpose', FieldKind::Text),
            new DraftField('payee', FieldKind::Text, false, ['max' => OtherOutflowData::MAX_PAYEE]),
            ...self::movementDetails(),
        ];
    }

    public function acceptsReceipts(Answers $a): bool
    {
        return true;
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $data = new OtherOutflowData(self::season($a), self::need($a->category()), self::movement($a), (string) $a->text('purpose'), $a->text('payee'));

        return new Posted([$this->tools->payments->postOtherOutflow($actor, $data, PostingService::key($draft), $draft->accepts(DraftWarning::PossibleDuplicate))]);
    }
}
