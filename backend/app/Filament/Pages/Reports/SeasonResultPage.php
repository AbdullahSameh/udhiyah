<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Domain\Farms\Farm;
use App\Domain\Reports\CowTrade;
use App\Domain\Reports\CowTradeKind;
use App\Domain\Reports\ReportService;
use App\Filament\Reports\ReportColumn;
use App\Filament\Reports\ReportTable;
use App\Filament\Resources\FarmOrders\FarmOrderResource;
use App\Filament\Support\Fields;
use App\Filament\Support\Show;
use App\Support\Money;
use BackedEnum;
use Filament\Support\Icons\Heroicon;

/** Every line stands alone. There is no line that adds them up (D-21). */
class SeasonResultPage extends ReportPage
{
    protected static ?string $slug = 'reports/season-result';

    protected static ?int $navigationSort = 4;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    public static function getNavigationLabel(): string
    {
        return __('Season result');
    }

    public function tables(): array
    {
        $season = $this->season();
        if ($season === null) {
            return [];
        }
        $result = app(ReportService::class)->seasonResult($season);
        $farms = Farm::query()->whereKey(array_keys($result->marginByFarm()))->orderBy('name')->pluck('name', 'id');

        return [
            new ReportTable(__('Season result'), [new ReportColumn('line', __('Line')), new ReportColumn('amount', __('Amount'), true)], [
                ['line' => __('Gross margin on fully booked cows'), 'amount' => $result->margin()],
                ['line' => __('Slaughtering fees charged to customers'), 'amount' => $result->feesCharged],
                ['line' => __('Paid to the butcher'), 'amount' => $result->butcherPaid],
                ['line' => __('Fees charged less paid to the butcher'), 'amount' => $result->slaughteringDifference()],
                ['line' => __('Slaughtering fee for places not booked'), 'amount' => $result->unallocatedFee],
                ['line' => __('Other expenses'), 'amount' => $result->otherOutflows],
                ['line' => __('Rounding difference in cow shares'), 'amount' => $result->cowRounding],
                ['line' => __('Rounding difference in slaughtering fees'), 'amount' => $result->feeRounding],
                ['line' => __('Kept from cancelled reservations'), 'amount' => $result->keptAmounts],
                ['line' => __('Remaining for farms'), 'amount' => self::sum($result->farms->hasFinal(), $result->farms->remaining())],
                ['line' => __('Overpaid to farms'), 'amount' => self::sum($result->farms->hasFinal(), $result->farms->overpaid())],
                ['line' => __('Paid to farms but on no order'), 'amount' => $result->farms->unallocated()],
            ], note: $result->reservationsNotFinal + $result->farms->notFinalCount() === 0 ? null : __(
                'Amounts not final and not in these lines: reservations :reservations, farm orders :orders',
                ['reservations' => $result->reservationsNotFinal, 'orders' => $result->farms->notFinalCount()],
            )),
            $this->cows(__('Fully booked cows'), $result->cows, CowTradeKind::FullyBooked, [
                new ReportColumn('selling', __('Selling value'), true),
                new ReportColumn('purchase', __('Purchase cost'), true),
                new ReportColumn('margin', __('Gross margin'), true),
            ], ['margin' => $result->margin()]),
            new ReportTable(
                __('Gross margin by farm'),
                [new ReportColumn('farm', __('Farm')), new ReportColumn('margin', __('Gross margin'), true)],
                array_values($farms->map(fn (string $name, int $id) => ['farm' => $name, 'margin' => $result->marginByFarm()[$id]])->all()),
                ['farm' => __('Total'), 'margin' => $result->margin()],
            ),
            $this->cows(__('Partly booked cows'), $result->cows, CowTradeKind::PartlyBooked, [
                new ReportColumn('purchase', __('Purchase cost'), true),
                new ReportColumn('booked', __('Booked value'), true),
                new ReportColumn('unsold', __('Value not booked'), true),
            ]),
            $this->cows(__('Cows without a group'), $result->cows, CowTradeKind::NoGroup, [new ReportColumn('purchase', __('Purchase cost'), true)]),
        ];
    }

    protected function filterFields(): array
    {
        return [Fields::anySeason()->selectablePlaceholder(false)];
    }

    protected function fileName(): string
    {
        return 'season-result';
    }

    /**
     * @param  list<CowTrade>  $trades
     * @param  list<ReportColumn>  $amounts
     * @param  array<string, Money>|null  $totals
     */
    private function cows(string $title, array $trades, CowTradeKind $kind, array $amounts, ?array $totals = null): ReportTable
    {
        $trades = array_values(array_filter($trades, fn (CowTrade $t) => $t->kind === $kind));

        return new ReportTable(
            $title,
            [
                new ReportColumn('reference', __('Cow')),
                new ReportColumn('tag', __('Tag number')),
                new ReportColumn('farm', __('Farm')),
                new ReportColumn('group', __('Group')),
                new ReportColumn('weight', __('Weight')),
                ...$amounts,
            ],
            array_map(fn (CowTrade $t) => [
                'reference' => $t->cow->reference,
                'tag' => $t->cow->tag,
                'farm' => $t->cow->farm->name,
                'group' => $t->cow->activeAssignment?->group->reference,
                'weight' => Show::weight($t->cow->weight_kg),
                'selling' => $t->selling,
                'purchase' => $t->purchase,
                'margin' => $t->margin ?? __('Not final'),
                'booked' => $t->booked ?? __('Not final'),
                'unsold' => $t->unsold ?? __('Not final'),
            ], $trades),
            $totals === null ? null : ['reference' => __('Total'), ...$totals],
            urls: array_map(fn (CowTrade $t) => FarmOrderResource::getUrl('view', ['record' => $t->cow->order]), $trades),
        );
    }
}
