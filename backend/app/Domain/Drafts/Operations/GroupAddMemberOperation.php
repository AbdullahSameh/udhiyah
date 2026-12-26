<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Reservations\Reservation;
use App\Domain\Shared\ActorContext;

class GroupAddMemberOperation extends GroupOperation
{
    public function fields(Answers $a): array
    {
        return [self::groupField(), self::ungroupedReservation()];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $this->tools->groups->addMember($actor, self::group($a), self::record($a, 'reservation', Reservation::class));

        return new Posted([self::group($a)]);
    }
}
