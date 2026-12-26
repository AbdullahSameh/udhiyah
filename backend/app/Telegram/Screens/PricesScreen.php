<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Drafts\DraftType;
use App\Domain\Seasons\SeasonService;
use App\Models\User;
use App\Presentation\DraftText;

final readonly class PricesScreen implements Screen
{
    public function __construct(private Facts $facts, private SeasonService $seasons) {}

    public function show(User $user, int $id, int $page): Message
    {
        $season = $this->seasons->current();
        if ($season === null) {
            return new Message(__('There is no season yet. Add one in the control panel.'), [[Button::menu()]]);
        }
        $start = fn (DraftType $type) => Button::start(DraftText::type($type), $type);

        return new Message(implode("\n", $this->facts->prices($season)), [
            ...($season->isOpen() ? Rows::of([$start(DraftType::SellingPrice), $start(DraftType::SlaughterFee), $start(DraftType::FarmPrice)]) : []),
            [Button::menu()],
        ]);
    }
}
