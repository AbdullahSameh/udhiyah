<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Finance\ReservationBalance;
use App\Domain\Reports\ReportService;
use App\Domain\Seasons\Season;
use App\Models\User;
use App\Presentation\Show;
use App\Support\Money;

final readonly class CustomerBalancesReport implements Screen
{
    public function __construct(private ReportService $reports) {}

    public function show(User $user, int $id, int $page): ?Message
    {
        $season = Season::query()->find($id);
        if ($season === null) {
            return null;
        }
        $report = $this->reports->customerBalances($season);
        $all = $report->summary;
        $owing = $report->owing();
        $sum = fn (Money $amount) => Show::sum($all->hasFinal(), $amount);

        return new Message(implode("\n", array_filter([
            __('Customer balances').' — '.$season->name,
            __('Total').': '.$sum($all->total()),
            __('Paid').': '.Show::money($all->netPaid()),
            __('Remaining').': '.$sum($all->remaining()),
            __('Overpaid').': '.$sum($all->overpaid()),
            __('Credit on cancelled reservations').': '.Show::money($all->creditOnCancelled()),
            __('Paid but on no reservation').': '.Show::money($all->unallocatedCredit),
            $all->notFinalCount() === 0 ? null : __('Reservations without a final amount, not in the total: :count', ['count' => $all->notFinalCount()]),
            $owing === [] ? __('Nobody owes a final amount.') : __('Who still owes:'),
        ])), [
            ...Rows::of(array_map(fn (ReservationBalance $b) => Button::open(
                Show::join($b->reservation->customer->name, $b->reservation->reference, Show::money($b->remaining())), ScreenCode::Customer, $b->reservation->customer_id,
            ), array_slice($owing, $page * Rows::PER_PAGE, Rows::PER_PAGE)), 1),
            ...Rows::pages($page, count($owing) > ($page + 1) * Rows::PER_PAGE, fn (string $label, int $to) => Button::open($label, ScreenCode::CustomerBalancesReport, $season->id, $to)),
            [Button::open(__('Reports'), ScreenCode::Reports, $season->id), Button::menu()],
        ]);
    }
}
