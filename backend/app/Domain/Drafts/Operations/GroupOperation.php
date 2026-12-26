<?php

declare(strict_types=1);

namespace App\Domain\Drafts\Operations;

use App\Domain\Drafts\Answers;
use App\Domain\Drafts\DraftField;
use App\Domain\Drafts\FieldKind;
use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupMember;

/** Changes in one group. */
abstract class GroupOperation extends Operation
{
    protected static function groupField(bool $closed = false): DraftField
    {
        return new DraftField('group', FieldKind::Group, options: ['closed' => $closed]);
    }

    protected static function memberField(Answers $a): DraftField
    {
        return new DraftField('member', FieldKind::Member, options: ['after' => ['group'], 'group' => $a->id('group')]);
    }

    protected static function ungroupedReservation(bool $required = true): DraftField
    {
        return new DraftField('reservation', FieldKind::Reservation, $required, ['ungrouped' => true]);
    }

    protected static function group(Answers $a): CowGroup
    {
        return self::record($a, 'group', CowGroup::class);
    }

    protected static function member(Answers $a): GroupMember
    {
        return self::record($a, 'member', GroupMember::class);
    }
}
