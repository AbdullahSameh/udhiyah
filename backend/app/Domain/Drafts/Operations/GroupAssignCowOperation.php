<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Farms\Cow;
use App\Domain\Groups\CowGroup;
use App\Domain\Shared\ActorContext;

class GroupAssignCowOperation extends GroupOperation
{
    public function fields(Answers $a): array
    {
        return [
            self::groupField(),
            new DraftField('cow', FieldKind::Cow, options: ['free' => true]),
            ...($this->current($a) === null ? [] : [self::reason()]),
        ];
    }

    public function lock(Answers $a): void
    {
        parent::lock($a);
        self::lockRow($a->record('group', CowGroup::class));
    }

    /** The cow it takes the place of. */
    public function basis(Answers $a): string
    {
        return 'cow:'.($this->current($a)->id ?? 0);
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $this->tools->groups->assignCow($actor, self::group($a), self::record($a, 'cow', Cow::class), replace: $this->current($a) !== null, reason: $a->text('reason'));

        return new Posted([self::group($a)]);
    }

    private function current(Answers $a): ?Cow
    {
        return $a->record('group', CowGroup::class)?->activeCow;
    }
}
