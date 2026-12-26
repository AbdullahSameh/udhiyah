<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Customers\Customer;
use App\Domain\Finance\FinancialTransaction;
use App\Models\User;
use App\Presentation\Show;

final class CustomerTransactionsScreen implements Screen
{
    public function show(User $user, int $id, int $page): ?Message
    {
        $c = Customer::query()->find($id);
        if ($c === null) {
            return null;
        }
        $found = FinancialTransaction::query()->where('customer_id', $c->id)->orderByDesc('id')->offset($page * Rows::PER_PAGE)->limit(Rows::PER_PAGE + 1)->get();
        $label = fn (FinancialTransaction $tx) => Show::join($tx->reference, Show::transactionType($tx->type), Show::money($tx->amount), $tx->occurred_on->toDateString());

        return new Message(__('Payments').' — '.$c->name.($found->isEmpty() ? "\n".__('Nothing here yet') : ''), [
            ...Rows::of(array_values($found->take(Rows::PER_PAGE)->map(fn (FinancialTransaction $tx) => Button::open($label($tx), ScreenCode::Transaction, $tx->id))->all()), 1),
            ...Rows::pages($page, $found->count() > Rows::PER_PAGE, fn (string $text, int $to) => Button::open($text, ScreenCode::CustomerTransactions, $c->id, $to)),
            [Button::open(__('Back'), ScreenCode::Customer, $c->id), Button::menu()],
        ]);
    }
}
