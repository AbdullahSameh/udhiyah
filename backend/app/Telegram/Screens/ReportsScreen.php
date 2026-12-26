<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonService;
use App\Models\User;
use App\Presentation\Show;

final readonly class ReportsScreen implements Screen
{
    public function __construct(private SeasonService $seasons) {}

    /** Another season is chosen with its id. */
    public function show(User $user, int $id, int $page): Message
    {
        $season = $id === 0 ? $this->seasons->current() : Season::query()->find($id);
        if ($season === null) {
            return new Message(__('There is no season yet. Add one in the control panel.'), [[Button::menu()]]);
        }
        $open = fn (string $label, ScreenCode $code) => Button::open($label, $code, $season->id);

        return new Message(__('Reports').' — '.$season->name.($season->isOpen() ? '' : ' ('.Show::seasonStatus($season->status).')'), [
            ...Rows::of([
                $open(__('Season overview'), ScreenCode::OverviewReport),
                $open(__('Customer balances'), ScreenCode::CustomerBalancesReport),
                $open(__('Farm accounts'), ScreenCode::FarmAccountsReport),
                $open(__('Season result'), ScreenCode::SeasonResultReport),
                $open(__('Cash flow'), ScreenCode::CashFlowReport),
                Season::query()->count() > 1 ? Button::open(__('Another season'), ScreenCode::Seasons) : null,
            ]),
            [Button::menu()],
        ]);
    }
}
