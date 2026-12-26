<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Drafts\DraftType;
use App\Domain\Farms\Farm;
use App\Models\User;
use App\Presentation\DraftText;

final class FarmsScreen implements Screen
{
    public function show(User $user, int $id, int $page): Message
    {
        $found = Farm::query()->orderBy('name')->orderBy('id')->offset($page * Rows::PER_PAGE)->limit(Rows::PER_PAGE + 1)->get();

        return new Message(__('Farms').($found->isEmpty() ? "\n".__('Nothing here yet') : ''), [
            ...Rows::of(array_values($found->take(Rows::PER_PAGE)->map(fn (Farm $f) => Button::open($f->name, ScreenCode::Farm, $f->id))->all()), 1),
            ...Rows::pages($page, $found->count() > Rows::PER_PAGE, fn (string $label, int $to) => Button::open($label, ScreenCode::Farms, 0, $to)),
            [Button::start(DraftText::type(DraftType::FarmCreate), DraftType::FarmCreate), Button::menu()],
        ]);
    }
}
