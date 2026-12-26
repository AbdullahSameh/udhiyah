<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Shared\ActorContext;

class GroupUnassignCowOperation extends GroupOperation
{
    public function fields(Answers $a): array
    {
        return [self::groupField(), self::reason()];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $this->tools->groups->unassignCow($actor, self::group($a), (string) $a->text('reason'));

        return new Posted([self::group($a)]);
    }
}
