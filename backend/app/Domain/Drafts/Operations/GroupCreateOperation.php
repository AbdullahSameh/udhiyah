<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Reservations\Reservation;
use App\Domain\Shared\ActorContext;

class GroupCreateOperation extends GroupOperation
{
    public function fields(Answers $a): array
    {
        return [self::ungroupedReservation(false), self::notes()];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $group = $this->tools->groups->createGroup($actor, self::season($a), $a->text('notes'));
        $first = $a->record('reservation', Reservation::class);
        if ($first !== null) {
            $this->tools->groups->addMember($actor, $group, $first);
        }

        return new Posted([$group]);
    }
}
