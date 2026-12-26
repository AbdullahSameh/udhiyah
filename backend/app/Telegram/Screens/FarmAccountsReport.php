<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Finance\InstallmentBalance;
use App\Domain\Reports\FarmAccount;
use App\Domain\Reports\ReportService;
use App\Domain\Seasons\Season;
use App\Models\User;
use App\Presentation\Show;
use App\Support\Money;

final readonly class FarmAccountsReport implements Screen
{
    public function __construct(private ReportService $reports) {}

    public function show(User $user, int $id, int $page): ?Message
    {
        $season = Season::query()->find($id);
        if ($season === null) {
            return null;
        }
        $report = $this->reports->farmAccounts($season);
        $sum = fn (Money $amount) => Show::sum($report->hasFinal(), $amount);

        return new Message(implode("\n", array_filter([
            __('Farm accounts').' — '.$season->name,
            __('Due to the farm').': '.$sum($report->payable()),
            __('Paid').': '.Show::money($report->paid()),
            __('Remaining').': '.$sum($report->remaining()),
            __('Overpaid').': '.$sum($report->overpaid()),
            __('Paid but on no order').': '.Show::money($report->unallocated()),
            $report->notFinalCount() === 0 ? null : __('Orders without a final amount, not in the total: :count', ['count' => $report->notFinalCount()]),
            $report->upcoming === [] ? null : __('Upcoming installments').':',
            ...array_map(fn (InstallmentBalance $i) => '• '.Show::join($i->installment->order->farm->name, $i->installment->order->reference, $i->installment->due_on?->toDateString() ?? __('Not set yet'),
                $i->remaining() === null ? null : __('remaining :amount', ['amount' => Show::money($i->remaining())])), array_slice($report->upcoming, 0, Rows::PER_PAGE)),
        ])), [
            ...Rows::of(array_map(fn (FarmAccount $f) => Button::open(
                Show::join($f->farm->name, __('remaining :amount', ['amount' => Show::sum($f->summary->hasFinal(), $f->summary->remaining())])), ScreenCode::Farm, $f->farm->id,
            ), array_slice($report->farms, $page * Rows::PER_PAGE, Rows::PER_PAGE)), 1),
            ...Rows::pages($page, count($report->farms) > ($page + 1) * Rows::PER_PAGE, fn (string $label, int $to) => Button::open($label, ScreenCode::FarmAccountsReport, $season->id, $to)),
            [Button::open(__('Reports'), ScreenCode::Reports, $season->id), Button::menu()],
        ]);
    }
}
