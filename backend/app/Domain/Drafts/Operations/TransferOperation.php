<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Drafts\PostingService;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\TransferData;
use App\Domain\Shared\ActorContext;

class TransferOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [
            new DraftField('account', FieldKind::Account),
            new DraftField('to_account', FieldKind::Account, options: ['after' => ['account'], 'except' => $a->id('account')]),
            new DraftField('amount', FieldKind::Money),
            new DraftField('method', FieldKind::Method, false),
            new DraftField('purpose', FieldKind::Text, false),
            ...self::movementDetails(),
        ];
    }

    public function acceptsReceipts(Answers $a): bool
    {
        return true;
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $data = new TransferData(self::season($a), self::movement($a), self::record($a, 'to_account', FinancialAccount::class), $a->text('purpose'));

        return new Posted([$this->tools->payments->postTransfer($actor, $data, PostingService::key($draft))]);
    }
}
