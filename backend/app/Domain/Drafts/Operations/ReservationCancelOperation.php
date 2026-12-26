<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Reservations\Reservation;
use App\Domain\Shared\ActorContext;

class ReservationCancelOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [new DraftField('reservation', FieldKind::Reservation), self::reason()];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        return new Posted([$this->tools->reservations->cancel($actor, self::record($a, 'reservation', Reservation::class), (string) $a->text('reason'))]);
    }
}
