<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Customers\Customer;
use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\DraftWarning;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Drafts\PostingService;
use App\Domain\Finance\RefundData;
use App\Domain\Reservations\Reservation;
use App\Domain\Shared\ActorContext;

/** Of a reservation, or of credit when the reservation is 0. */
class RefundOperation extends Operation
{
    public function fields(Answers $a): array
    {
        $isKnown = $a->id('reservation') !== null && ! $a->knows('customer');

        return [
            ...($isKnown ? [] : [new DraftField('customer', FieldKind::Customer, options: ['existing' => true])]),
            new DraftField('reservation', FieldKind::Reservation, options: [
                'after' => ['customer'], 'status' => 'any', 'customer' => $a->id('customer'), 'none' => $a->id('customer') !== null,
            ]),
            ...self::movementFields(),
            self::reason(),
            ...self::movementDetails(),
        ];
    }

    public function acceptsReceipts(Answers $a): bool
    {
        return true;
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $reservation = $a->record('reservation', Reservation::class);
        $reason = (string) $a->text('reason');
        $data = $reservation === null
            ? RefundData::forCredit(self::season($a), self::record($a, 'customer', Customer::class), self::movement($a), $reason)
            : RefundData::forReservation($reservation, self::movement($a), $reason);
        $tx = $this->tools->refunds->refund($actor, $data, PostingService::key($draft), $draft->accepts(DraftWarning::PossibleDuplicate));

        return new Posted([$tx, ...($reservation === null ? [] : [$reservation])]);
    }
}
