<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Drafts\DraftType;
use App\Domain\Seasons\SeasonService;
use App\Models\User;
use App\Presentation\DraftText;
use App\Presentation\Show;

final readonly class MainMenu implements Screen
{
    public function __construct(private SeasonService $seasons) {}

    public function show(User $user, int $id, int $page): Message
    {
        $season = $this->seasons->current();
        $start = fn (DraftType $type) => Button::start(DraftText::type($type), $type);

        return new Message(implode("\n", array_filter([
            __('What would you like to do?'),
            $season === null ? __('There is no season yet. Add one in the control panel.') : __('Season').': '.$season->name.($season->isOpen() ? '' : ' ('.Show::seasonStatus($season->status).')'),
            __('You can also send a customer number, a name, a reference such as RES-0107, or a payment message.'),
        ])), Rows::of([
            $start(DraftType::CustomerPayment), $start(DraftType::Reservation),
            $start(DraftType::FarmPayment), $start(DraftType::OtherOutflow),
            $start(DraftType::CustomerCreate), $start(DraftType::Refund),
            $start(DraftType::Correction), $start(DraftType::Transfer),
            Button::open(__('Groups'), ScreenCode::Groups), Button::open(__('Farms'), ScreenCode::Farms),
            Button::open(__('Prices of the season'), ScreenCode::Prices), Button::open(__('Find a customer'), ScreenCode::FindHelp),
            Button::open(__('Reports'), ScreenCode::Reports), Button::open(__('Unfinished operations'), ScreenCode::Pending),
            Button::open(__('Language'), ScreenCode::Language),
        ]));
    }
}
