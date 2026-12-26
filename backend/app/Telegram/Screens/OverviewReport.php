<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Reports\FarmCows;
use App\Domain\Reports\ReportService;
use App\Domain\Seasons\Season;
use App\Models\User;
use App\Presentation\Show;

final readonly class OverviewReport implements Screen
{
    public function __construct(private ReportService $reports) {}

    public function show(User $user, int $id, int $page): ?Message
    {
        $season = Season::query()->find($id);
        if ($season === null) {
            return null;
        }
        $o = $this->reports->overview($season);

        return new Message(implode("\n", [
            __('Season overview').' — '.$season->name,
            '',
            __('Active reservations').': '.$o->activeReservations,
            __('Cancelled reservations').': '.$o->cancelledReservations,
            __('Reservations not in a group yet').': '.$o->withoutGroup,
            __('Booked, in cows').': '.Show::cows($o->bookedUnits),
            __('Full groups').': '.$o->fullGroups,
            __('Groups with room').': '.$o->groupsWithRoom,
            __('Groups waiting for a cow').': '.$o->groupsWaitingForCow,
            ...($o->farms === [] ? [] : ['', __('Cows from farms').':']),
            ...array_map(fn (FarmCows $f) => "• {$f->farm->name}: ".__('agreed :agreed, registered :registered, remaining :remaining', [
                'agreed' => $f->counts->agreed, 'registered' => $f->counts->registered, 'remaining' => $f->counts->remaining,
            ]), $o->farms),
        ]), [
            [Button::open(__('Reports'), ScreenCode::Reports, $season->id), Button::menu()],
        ]);
    }
}
