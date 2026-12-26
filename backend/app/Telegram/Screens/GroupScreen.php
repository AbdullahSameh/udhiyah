<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Drafts\DraftType;
use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupAllocationService;
use App\Models\User;
use App\Presentation\DraftText;

final readonly class GroupScreen implements Screen
{
    public function __construct(private Facts $facts, private GroupAllocationService $groups) {}

    public function show(User $user, int $id, int $page): ?Message
    {
        $g = CowGroup::query()->find($id);
        if ($g === null) {
            return null;
        }
        $state = $this->groups->state($g);
        $isOpen = $g->season->isOpen();
        $canChange = $isOpen && $g->isOpen();
        $hasRoom = $state->availableUnits > 0 && $state->participants < GroupAllocationService::MAX_PARTICIPANTS;
        $hasMembers = $state->participants > 0;
        $start = fn (DraftType $type, ?string $label = null) => Button::start($label ?? DraftText::type($type), $type, 'group', $g->id);

        return new Message(implode("\n", $this->facts->group($g)), [
            ...Rows::of([
                $canChange && $hasRoom ? $start(DraftType::GroupAddMember) : null,
                $canChange && $hasMembers ? $start(DraftType::GroupRemoveMember) : null,
                $canChange && $hasMembers ? $start(DraftType::GroupMoveMember) : null,
                $canChange && $hasMembers ? $start(DraftType::GroupReplaceMember) : null,
                $canChange ? $start(DraftType::GroupAssignCow, $g->activeCow === null ? null : __('Replace the cow')) : null,
                $canChange && $g->activeCow !== null ? $start(DraftType::GroupUnassignCow) : null,
                $canChange ? $start(DraftType::GroupClose) : null,
                $isOpen && ! $g->isOpen() ? $start(DraftType::GroupReopen) : null,
                $g->activeCow === null ? null : Button::open($g->activeCow->reference, ScreenCode::Cow, $g->activeCow->id),
            ]),
            [Button::open(__('Groups'), ScreenCode::Groups), Button::menu()],
        ]);
    }
}
