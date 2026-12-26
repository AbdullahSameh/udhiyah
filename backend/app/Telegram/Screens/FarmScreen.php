<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Drafts\DraftType;
use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmOrder;
use App\Domain\Seasons\SeasonService;
use App\Models\User;
use App\Presentation\DraftText;

final readonly class FarmScreen implements Screen
{
    public function __construct(private Facts $facts, private SeasonService $seasons) {}

    public function show(User $user, int $id, int $page): ?Message
    {
        $f = Farm::query()->find($id);
        if ($f === null) {
            return null;
        }
        $season = $this->seasons->current();
        $isOpen = $season?->isOpen() === true;
        $orders = $season === null ? collect() : FarmOrder::query()->where(['season_id' => $season->id, 'farm_id' => $f->id])->orderBy('id')
            ->offset($page * Rows::PER_PAGE)->limit(Rows::PER_PAGE + 1)->get();
        $start = fn (DraftType $type) => Button::start(DraftText::type($type), $type, 'farm', $f->id);

        return new Message(implode("\n", $this->facts->farm($f, $season)), [
            ...Rows::of(array_values($orders->take(Rows::PER_PAGE)->map(fn (FarmOrder $o) => Button::open($o->reference, ScreenCode::FarmOrder, $o->id))->all())),
            ...Rows::pages($page, $orders->count() > Rows::PER_PAGE, fn (string $label, int $to) => Button::open($label, ScreenCode::Farm, $f->id, $to)),
            ...($isOpen ? Rows::of([$start(DraftType::FarmPrice), $start(DraftType::FarmOrder), $start(DraftType::FarmPayment)]) : []),
            [Button::open(__('Farms'), ScreenCode::Farms), Button::menu()],
        ]);
    }
}
