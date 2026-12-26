<?php

declare(strict_types=1);

namespace App\Telegram\Screens;

use App\Domain\Farms\Farm;
use App\Domain\Reports\ReportService;
use App\Domain\Seasons\Season;
use App\Models\User;
use App\Presentation\Show;
use App\Support\Money;

/** Every line stands alone. There is no line that adds them up (D-21). */
final readonly class SeasonResultReport implements Screen
{
    public function __construct(private ReportService $reports) {}

    public function show(User $user, int $id, int $page): ?Message
    {
        $season = Season::query()->find($id);
        if ($season === null) {
            return null;
        }
        $r = $this->reports->seasonResult($season);
        $margins = $r->marginByFarm();
        $farms = Farm::query()->whereKey(array_keys($margins))->orderBy('name')->get();
        $line = fn (string $label, Money $amount) => $label.': '.Show::money($amount);

        return new Message(implode("\n", array_filter([
            __('Season result').' — '.$season->name,
            $line(__('Gross margin on fully booked cows'), $r->margin()),
            ...array_values($farms->map(fn (Farm $f) => '• '.$line($f->name, $margins[$f->id]))->all()),
            $line(__('Slaughtering fees charged to customers'), $r->feesCharged),
            $line(__('Paid to the butcher'), $r->butcherPaid),
            $line(__('Fees charged less paid to the butcher'), $r->slaughteringDifference()),
            $line(__('Slaughtering fee for places not booked'), $r->unallocatedFee),
            $line(__('Other expenses'), $r->otherOutflows),
            $line(__('Rounding difference in cow shares'), $r->cowRounding),
            $line(__('Rounding difference in slaughtering fees'), $r->feeRounding),
            $line(__('Kept from cancelled reservations'), $r->keptAmounts),
            __('Remaining for farms').': '.Show::sum($r->farms->hasFinal(), $r->farms->remaining()),
            __('Overpaid to farms').': '.Show::sum($r->farms->hasFinal(), $r->farms->overpaid()),
            $line(__('Paid to farms but on no order'), $r->farms->unallocated()),
            $r->reservationsNotFinal + $r->farms->notFinalCount() === 0 ? null : __(
                'Amounts not final and not in these lines: reservations :reservations, farm orders :orders',
                ['reservations' => $r->reservationsNotFinal, 'orders' => $r->farms->notFinalCount()],
            ),
        ])), [
            [Button::open(__('Reports'), ScreenCode::Reports, $season->id), Button::menu()],
        ]);
    }
}
