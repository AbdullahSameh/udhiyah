<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftWarning;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\HasSplit;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Drafts\PostingService;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\AllocationLine;
use App\Domain\Finance\AllocationLines;
use App\Domain\Finance\FarmPaymentData;
use App\Domain\Shared\ActorContext;

class FarmPaymentOperation extends Operation implements HasSplit
{
    public function fields(Answers $a): array
    {
        $farm = $a->id('farm');
        $hasOrders = $farm !== null && FarmOrder::query()->where(['season_id' => $a->seasonId, 'farm_id' => $farm])->exists();

        return [
            new DraftField('farm', FieldKind::Farm),
            ...self::movementFields(),
            new DraftField('lines', FieldKind::Lines, $hasOrders, ['after' => ['farm'], 'farm' => $farm ?? 0]),
            ...self::movementDetails(),
        ];
    }

    public function acceptsReceipts(Answers $a): bool
    {
        return true;
    }

    /** @return list<AllocationLine> */
    public function split(Answers $a): array
    {
        return AllocationLines::resolve(self::need($a->money('amount')), $a->lines('lines') ?? []);
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $data = new FarmPaymentData(self::season($a), self::record($a, 'farm', Farm::class), self::movement($a), $this->split($a));

        return new Posted([$this->tools->payments->postFarmPayment($actor, $data, PostingService::key($draft), $draft->accepts(DraftWarning::PossibleDuplicate))]);
    }
}
