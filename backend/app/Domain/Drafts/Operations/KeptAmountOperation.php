<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Reservations\Reservation;
use App\Domain\Reservations\ReservationStatus;
use App\Domain\Shared\ActorContext;

class KeptAmountOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [
            new DraftField('reservation', FieldKind::Reservation, options: ['status' => ReservationStatus::Cancelled]),
            new DraftField('amount', FieldKind::MoneyOrZero),
            self::reason(),
        ];
    }

    public function basis(Answers $a): ?string
    {
        return self::versionOf($a->record('reservation', Reservation::class));
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        return new Posted([$this->tools->refunds->setKeptAmount($actor, self::record($a, 'reservation', Reservation::class), self::need($a->money('amount')),
            (string) $a->text('reason'), self::expectedVersion($draft))]);
    }
}
