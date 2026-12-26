<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Farms\Cow;
use App\Domain\Farms\FarmOrder;
use App\Models\User;
use App\Presentation\Show;

/** The cows of one order. */
final class CowsScreen implements Screen
{
    public function show(User $user, int $id, int $page): ?Message
    {
        $o = FarmOrder::query()->find($id);
        if ($o === null) {
            return null;
        }
        $found = $o->cows()->with('farm')->orderByRaw('removed_at IS NOT NULL')->orderBy('id')->offset($page * Rows::PER_PAGE)->limit(Rows::PER_PAGE + 1)->get();

        return new Message(__('Cows').' — '.Show::join($o->reference, $o->farm->name), [
            ...Rows::of(array_values($found->take(Rows::PER_PAGE)->map(fn (Cow $c) => Button::open(Show::join($c->reference, $c->tag, $c->isRemoved() ? __('Removed cow') : Show::weight($c->weight_kg)), ScreenCode::Cow, $c->id))->all()), 1),
            ...Rows::pages($page, $found->count() > Rows::PER_PAGE, fn (string $label, int $to) => Button::open($label, ScreenCode::Cows, $o->id, $to)),
            [Button::open(__('Back'), ScreenCode::FarmOrder, $o->id), Button::menu()],
        ]);
    }
}
