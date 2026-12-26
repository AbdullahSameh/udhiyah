<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Drafts\DraftType;
use App\Domain\Groups\CowGroup;
use App\Domain\Reports\ReportService;
use App\Domain\Seasons\SeasonService;
use App\Models\User;
use App\Presentation\DraftText;
use App\Presentation\Show;

final readonly class GroupsScreen implements Screen
{
    public function __construct(private SeasonService $seasons, private ReportService $reports) {}

    public function show(User $user, int $id, int $page): Message
    {
        $season = $this->seasons->current();
        if ($season === null) {
            return new Message(__('There is no season yet. Add one in the control panel.'), [[Button::menu()]]);
        }
        $overview = $this->reports->overview($season);
        $found = CowGroup::query()->where('season_id', $season->id)->with('activeCow.farm')->orderBy('id')->offset($page * Rows::PER_PAGE)->limit(Rows::PER_PAGE + 1)->get();

        return new Message(implode("\n", [
            __('Groups').' — '.$season->name,
            __('Groups with room').': '.$overview->groupsWithRoom,
            __('Full groups').': '.$overview->fullGroups,
            __('Groups waiting for a cow').': '.$overview->groupsWaitingForCow,
            __('Reservations not in a group yet').': '.$overview->withoutGroup,
        ]), [
            ...Rows::of(array_values($found->take(Rows::PER_PAGE)->map(fn (CowGroup $g) => Button::open(DraftText::choice($g).($g->isOpen() ? '' : ' — '.Show::groupStatus($g->status)), ScreenCode::Group, $g->id))->all()), 1),
            ...Rows::pages($page, $found->count() > Rows::PER_PAGE, fn (string $label, int $to) => Button::open($label, ScreenCode::Groups, 0, $to)),
            ...Rows::of([$season->isOpen() ? Button::start(DraftText::type(DraftType::GroupCreate), DraftType::GroupCreate) : null, Button::menu()]),
        ]);
    }
}
