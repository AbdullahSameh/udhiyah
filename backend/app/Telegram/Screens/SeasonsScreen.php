<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Seasons\Season;
use App\Models\User;
use App\Presentation\Show;

/** Closed ones too: only to read their reports. */
final class SeasonsScreen implements Screen
{
    public function show(User $user, int $id, int $page): Message
    {
        $found = Season::query()->orderByDesc('year')->offset($page * Rows::PER_PAGE)->limit(Rows::PER_PAGE + 1)->get();

        return new Message(__('Which season?'), [
            ...Rows::of(array_values($found->take(Rows::PER_PAGE)->map(fn (Season $s) => Button::open($s->name.($s->isOpen() ? '' : ' ('.Show::seasonStatus($s->status).')'), ScreenCode::Reports, $s->id))->all()), 1),
            ...Rows::pages($page, $found->count() > Rows::PER_PAGE, fn (string $label, int $to) => Button::open($label, ScreenCode::Seasons, 0, $to)),
            [Button::menu()],
        ]);
    }
}
