<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Drafts\OperationDraft;
use App\Models\User;
use App\Presentation\DraftText;
use App\Presentation\Show;
use App\Telegram\Conversation\DraftAction;

/** Of everybody: any user may finish what another one started (A-33). */
final class PendingScreen implements Screen
{
    public function show(User $user, int $id, int $page): Message
    {
        $found = OperationDraft::query()->unfinished()->with('createdBy')->orderByDesc('id')->offset($page * Rows::PER_PAGE)->limit(Rows::PER_PAGE + 1)->get();
        $label = fn (OperationDraft $d) => Show::join($d->reference, DraftText::type($d->type), DraftText::about($d), $d->createdBy->name, $d->created_at->diffForHumans(short: true));

        return new Message(__('Unfinished operations').': '.OperationDraft::query()->unfinished()->count(), [
            ...Rows::of(array_values($found->take(Rows::PER_PAGE)->map(fn (OperationDraft $d) => Button::draft($label($d), DraftAction::View, $d))->all()), 1),
            ...Rows::pages($page, $found->count() > Rows::PER_PAGE, fn (string $text, int $to) => Button::open($text, ScreenCode::Pending, 0, $to)),
            [Button::menu()],
        ]);
    }
}
