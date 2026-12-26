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
use App\Domain\Finance\AllocationLine;
use App\Domain\Finance\CustomerPaymentData;
use App\Domain\Reservations\ReservationService;
use App\Domain\Shared\ActorContext;

class ReservationOperation extends Operation
{
    public function fields(Answers $a): array
    {
        $withPayment = $a->flag('with_payment') === true;

        return [
            new DraftField('customer', FieldKind::Customer),
            new DraftField('share', FieldKind::Share),
            new DraftField('with_payment', FieldKind::YesNo),
            ...($withPayment ? self::movementFields() : []),
            new DraftField('beneficiary', FieldKind::Text, false, ['max' => ReservationService::MAX_BENEFICIARY]),
            self::notes(),
            ...($withPayment ? self::movementDetails() : []),
        ];
    }

    public function acceptsReceipts(Answers $a): bool
    {
        return $a->flag('with_payment') !== false;
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $customer = $this->tools->draftCustomers->settle($actor, self::need($a->customer('customer')));
        $reservation = $this->tools->reservations->create($actor, self::season($a), $customer, self::need($a->share('share')), $a->text('beneficiary'), $a->text('notes'));
        if ($a->flag('with_payment') !== true) {
            return new Posted([$reservation]);
        }
        $movement = self::movement($a);
        $tx = $this->tools->payments->postCustomerPayment($actor, new CustomerPaymentData(self::season($a), $customer, $movement, [new AllocationLine($reservation, $movement->amount)]),
            PostingService::key($draft), $draft->accepts(DraftWarning::PossibleDuplicate));

        return new Posted([$reservation, $tx]);
    }
}
