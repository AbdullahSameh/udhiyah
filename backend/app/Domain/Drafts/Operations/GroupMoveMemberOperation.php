<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Drafts\OperationDraft;
use App\Domain\Drafts\Posted;
use App\Domain\Groups\CowGroup;
use App\Domain\Shared\ActorContext;

class GroupMoveMemberOperation extends GroupOperation
{
    public function fields(Answers $a): array
    {
        return [
            self::groupField(),
            self::memberField($a),
            new DraftField('other_group', FieldKind::Group, options: ['after' => ['group'], 'except' => $a->id('group')]),
            self::reason(),
        ];
    }

    public function post(ActorContext $actor, OperationDraft $draft, Answers $a): Posted
    {
        $target = self::record($a, 'other_group', CowGroup::class);
        $this->tools->groups->moveMember($actor, self::member($a), $target, (string) $a->text('reason'));

        return new Posted([self::group($a), $target]);
    }
}
