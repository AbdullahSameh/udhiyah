<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Customers\Customer;
use App\Models\User;
use App\Presentation\DraftText;
use App\Telegram\Conversation\Asked;
use App\Telegram\Conversation\Sessions;

/** Customers that match what the user wrote. The text is in the session, never in a button. */
final readonly class SearchScreen implements Screen
{
    public function __construct(private Sessions $sessions) {}

    public function show(User $user, int $id, int $page): ?Message
    {
        $text = $this->sessions->of($user)->data[Asked::SEARCH] ?? null;
        if (! is_string($text)) {
            return null;
        }
        $found = Customer::query()->matching($text)->with('primaryPhone')->orderBy('name')->orderBy('id')->offset($page * Rows::PER_PAGE)->limit(Rows::PER_PAGE + 1)->get();

        return new Message(__('Which customer?'), [
            ...Rows::of(array_values($found->take(Rows::PER_PAGE)->map(fn (Customer $c) => Button::open(DraftText::choice($c), ScreenCode::Customer, $c->id))->all()), 1),
            ...Rows::pages($page, $found->count() > Rows::PER_PAGE, fn (string $label, int $to) => Button::open($label, ScreenCode::Search, 0, $to)),
            [Button::menu()],
        ]);
    }
}
