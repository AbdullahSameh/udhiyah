<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Customers\Customer;
use App\Domain\Reservations\Reservation;
use App\Models\User;
use App\Presentation\Show;

final class CustomerReservationsScreen implements Screen
{
    public function show(User $user, int $id, int $page): ?Message
    {
        $c = Customer::query()->find($id);
        if ($c === null) {
            return null;
        }
        $found = $c->reservations()->with(['season', 'customer'])->orderByDesc('season_id')->orderBy('id')->offset($page * Rows::PER_PAGE)->limit(Rows::PER_PAGE + 1)->get();
        $label = fn (Reservation $r) => Show::join($r->reference, Show::share($r->share()), $r->isActive() ? $r->beneficiary_name : Show::reservationStatus($r->status), $r->season->is_current ? null : $r->season->name);

        return new Message(__('Reservations').' — '.$c->name.($found->isEmpty() ? "\n".__('Nothing here yet') : ''), [
            ...Rows::of(array_values($found->take(Rows::PER_PAGE)->map(fn (Reservation $r) => Button::open($label($r), ScreenCode::Reservation, $r->id))->all()), 1),
            ...Rows::pages($page, $found->count() > Rows::PER_PAGE, fn (string $text, int $to) => Button::open($text, ScreenCode::CustomerReservations, $c->id, $to)),
            [Button::open(__('Back'), ScreenCode::Customer, $c->id), Button::menu()],
        ]);
    }
}
