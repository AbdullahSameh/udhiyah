<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Reports\CashFlowFilter;
use App\Domain\Reports\ReportService;
use App\Domain\Seasons\Season;
use App\Domain\Shared\BusinessDate;
use App\Models\User;
use App\Presentation\Show;
use App\Support\Money;

final readonly class CashFlowReport implements Screen
{
    public function __construct(private ReportService $reports) {}

    /** The page is the period. */
    private const int TODAY = 0;

    private const int WEEK = 1;

    private const int SEASON = 2;

    public function show(User $user, int $id, int $page): ?Message
    {
        $season = Season::query()->find($id);
        if ($season === null) {
            return null;
        }
        $today = BusinessDate::today();
        $periods = [self::TODAY => __('Today'), self::WEEK => __('Last 7 days'), self::SEASON => __('The whole season')];
        $period = isset($periods[$page]) ? $page : self::TODAY;
        $from = match ($period) {
            self::TODAY => $today,
            self::WEEK => $today->subDays(6),
            default => null,
        };
        $flow = $this->reports->cashFlow(new CashFlowFilter($season, $from, $from === null ? null : $today));
        $line = fn (string $label, Money $amount) => $label.': '.Show::money($amount);

        return new Message(implode("\n", [
            __('Net cash flow (not profit)').' — '.$season->name,
            $periods[$period].($from === null ? '' : ' ('.($from->equalTo($today) ? $today->toDateString() : Show::change($from->toDateString(), $today->toDateString())).')'),
            '',
            $line(__('Received from customers'), $flow->customerPayments),
            $line(__('Refunded to customers'), $flow->customerRefunds),
            $line(__('Paid to farms'), $flow->farmPayments),
            $line(__('Paid to the butcher'), $flow->slaughtering),
            $line(__('Other expenses'), $flow->otherOutflows),
            $line(__('Total in'), $flow->inflow()),
            $line(__('Total out'), $flow->outflow()),
            $line(__('Net cash flow (not profit)'), $flow->net()),
        ]), [
            array_map(fn (int $key, string $label) => Button::open($label, ScreenCode::CashFlowReport, $season->id, $key), array_keys($periods), $periods),
            [Button::open(__('Reports'), ScreenCode::Reports, $season->id), Button::menu()],
        ]);
    }
}
