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

class ReservationShareOperation extends Operation
{
    public function fields(Answers $a): array
    {
        return [new DraftField('reservation', FieldKind::Reservation), new DraftField('share', FieldKind::Share), self::reason()];
    }

    public function lock(Answers $a): void
    {
        parent::lock($a);
        self::lockRow($a->record('reservation', Reservation::class));
    }

    public function basis(Answers $a): ?string
    {
        return self::versionOf($a->record('reservation', Reservation::class));
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        return new Posted([$this->tools->reservations->changeShare($actor, self::record($a, 'reservation', Reservation::class), self::need($a->share('share')), (string) $a->text('reason'))]);
    }
}
