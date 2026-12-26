<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Reservations\Reservation;
use App\Domain\Shared\ActorContext;

class GroupReplaceMemberOperation extends GroupOperation
{
    public function fields(Answers $a): array
    {
        return [self::groupField(), self::memberField($a), self::ungroupedReservation(), self::reason()];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $this->tools->groups->removeMember($actor, self::member($a), (string) $a->text('reason'));
        $this->tools->groups->addMember($actor, self::group($a), self::record($a, 'reservation', Reservation::class));

        return new Posted([self::group($a)]);
    }
}
