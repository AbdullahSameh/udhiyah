<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerService;
use App\Domain\Drafts\DraftType;
use App\Domain\Finance\BalanceService;
use App\Domain\Seasons\SeasonService;
use App\Models\User;
use App\Presentation\DraftText;

final readonly class CustomerScreen implements Screen
{
    public function __construct(private Facts $facts, private SeasonService $seasons, private BalanceService $balances) {}

    public function show(User $user, int $id, int $page): ?Message
    {
        $c = Customer::query()->find($id);
        if ($c === null) {
            return null;
        }
        $season = $this->seasons->current();
        $phones = $c->phones()->count();
        $isOpen = $season?->isOpen() === true;
        $hasCredit = $isOpen && ! $this->balances->customerCredit($c->id, $season->id)->isZero();
        $start = fn (DraftType $type) => Button::start(DraftText::type($type), $type, 'customer', $c->id);

        return new Message(implode("\n", $this->facts->customer($c, $season)), [
            ...Rows::of([
                Button::open(__('Reservations'), ScreenCode::CustomerReservations, $c->id),
                Button::open(__('Payments'), ScreenCode::CustomerTransactions, $c->id),
                $isOpen ? $start(DraftType::Reservation) : null,
                $isOpen ? Button::start(DraftText::type(DraftType::CustomerPayment), DraftType::CustomerPayment, 'payer', $c->id) : null,
                $hasCredit ? Button::start(__('Refund the credit'), DraftType::Refund, 'credit', $c->id) : null,
                $start(DraftType::CustomerRename),
                $phones < CustomerService::MAX_PHONES ? $start(DraftType::CustomerAddPhone) : null,
                $phones > 1 ? $start(DraftType::CustomerPrimaryPhone) : null,
                $phones > 1 ? $start(DraftType::CustomerReleasePhone) : null,
                $start(DraftType::CustomerNotes),
            ]),
            [Button::menu()],
        ]);
    }
}
