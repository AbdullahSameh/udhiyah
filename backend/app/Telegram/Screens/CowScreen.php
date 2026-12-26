<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Drafts\DraftType;
use App\Domain\Farms\Cow;
use App\Models\User;
use App\Presentation\DraftText;

final readonly class CowScreen implements Screen
{
    public function __construct(private Facts $facts) {}

    public function show(User $user, int $id, int $page): ?Message
    {
        $c = Cow::query()->find($id);
        if ($c === null) {
            return null;
        }
        $canChange = $c->season->isOpen() && ! $c->isRemoved();
        $start = fn (DraftType $type) => $canChange ? Button::start(DraftText::type($type), $type, 'cow', $c->id) : null;
        $group = $c->activeAssignment?->group;

        return new Message(implode("\n", $this->facts->cow($c)), [
            ...Rows::of([
                $start(DraftType::CowWeight), $start(DraftType::CowTag), $start(DraftType::CowRemove),
                $group === null ? null : Button::open($group->reference, ScreenCode::Group, $group->id),
                Button::open($c->order->reference, ScreenCode::FarmOrder, $c->farm_order_id),
            ]),
            [Button::menu()],
        ]);
    }
}
