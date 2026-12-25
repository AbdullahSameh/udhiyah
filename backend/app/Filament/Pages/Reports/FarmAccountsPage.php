<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Domain\Farms\Farm;
use App\Domain\Finance\FarmOrderBalance;
use App\Domain\Finance\InstallmentBalance;
use App\Domain\Reports\FarmAccount;
use App\Domain\Reports\ReportService;
use App\Filament\Reports\ReportColumn;
use App\Filament\Reports\ReportTable;
use App\Filament\Resources\FarmOrders\FarmOrderResource;
use App\Filament\Resources\Farms\FarmResource;
use App\Filament\Support\Fields;
use BackedEnum;
use Filament\Support\Icons\Heroicon;

/** What was paid too much, and money on no order, never lower what is owed on another order (D-22). */
class FarmAccountsPage extends ReportPage
{
    protected static ?string $slug = 'reports/farms';

    protected static ?int $navigationSort = 3;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHomeModern;

    public static function getNavigationLabel(): string
    {
        return __('Farm accounts');
    }

    public function tables(): array
    {
        $season = $this->season();
        if ($season === null) {
            return [];
        }
        $report = app(ReportService::class)->farmAccounts($season, Farm::query()->find($this->filter('farm_id')));
        $notFinal = $report->notFinalCount();
        $note = $notFinal === 0 ? null : __('Orders without a final amount, not in the total: :count', ['count' => $notFinal]);
        $orders = array_merge(...array_map(fn (FarmAccount $f) => array_map(fn (FarmOrderBalance $b) => [$f->farm, $b], $f->summary->orders), $report->farms));
        $money = [
            new ReportColumn('payable', __('Due to the farm'), true),
            new ReportColumn('paid', __('Paid'), true),
            new ReportColumn('remaining', __('Remaining'), true),
            new ReportColumn('overpaid', __('Overpaid'), true),
        ];
        $totals = [
            'payable' => self::sum($report->hasFinal(), $report->payable()),
            'paid' => $report->paid(),
            'remaining' => self::sum($report->hasFinal(), $report->remaining()),
            'overpaid' => self::sum($report->hasFinal(), $report->overpaid()),
        ];

        return [
            new ReportTable(
                __('Farms'),
                [new ReportColumn('farm', __('Farm')), ...$money, new ReportColumn('unallocated', __('Paid but on no order'), true), new ReportColumn('not_final', __('Orders not final'))],
                array_map(fn (FarmAccount $f) => [
                    'farm' => $f->farm->name,
                    'payable' => self::sum($f->summary->hasFinal(), $f->summary->payable()),
                    'paid' => $f->summary->paid(),
                    'remaining' => self::sum($f->summary->hasFinal(), $f->summary->remaining()),
                    'overpaid' => self::sum($f->summary->hasFinal(), $f->summary->overpaid()),
                    'unallocated' => $f->summary->unallocated,
                    'not_final' => $f->summary->notFinalCount(),
                ], $report->farms),
                ['farm' => __('Total'), ...$totals, 'unallocated' => $report->unallocated(), 'not_final' => $notFinal],
                $note,
                array_map(fn (FarmAccount $f) => FarmResource::getUrl('view', ['record' => $f->farm]), $report->farms),
            ),
            new ReportTable(
                __('Farm orders'),
                [
                    new ReportColumn('reference', __('Reference')),
                    new ReportColumn('farm', __('Farm')),
                    new ReportColumn('agreed', __('Agreed cows')),
                    new ReportColumn('registered', __('Registered cows')),
                    ...$money,
                ],
                array_map(fn (array $row) => [
                    'reference' => $row[1]->order->reference,
                    'farm' => $row[0]->name,
                    'agreed' => $row[1]->order->agreed_count,
                    'registered' => $row[1]->order->registeredCows->count(),
                    'payable' => $row[1]->payable,
                    'paid' => $row[1]->paid,
                    'remaining' => $row[1]->remaining() ?? __('Not final'),
                    'overpaid' => $row[1]->overpaid() ?? __('Not final'),
                ], $orders),
                ['reference' => __('Total'), ...$totals],
                $note,
                array_map(fn (array $row) => FarmOrderResource::getUrl('view', ['record' => $row[1]->order]), $orders),
            ),
            new ReportTable(
                __('Upcoming installments'),
                [
                    new ReportColumn('due_on', __('Due on')),
                    new ReportColumn('farm', __('Farm')),
                    new ReportColumn('reference', __('Farm order')),
                    new ReportColumn('seq', __('Number')),
                    new ReportColumn('planned', __('Planned amount'), true),
                    new ReportColumn('paid', __('Paid'), true),
                    new ReportColumn('remaining', __('Remaining'), true),
                ],
                array_map(fn (InstallmentBalance $b) => [
                    'due_on' => $b->installment->due_on?->toDateString(),
                    'farm' => $b->installment->order->farm->name,
                    'reference' => $b->installment->order->reference,
                    'seq' => $b->installment->seq,
                    'planned' => $b->installment->planned_amount ?? __('Not set yet'),
                    'paid' => $b->paid,
                    'remaining' => $b->remaining() ?? __('Not set yet'),
                ], $report->upcoming),
                urls: array_map(fn (InstallmentBalance $b) => FarmOrderResource::getUrl('view', ['record' => $b->installment->order]), $report->upcoming),
            ),
        ];
    }

    protected function filterFields(): array
    {
        return [Fields::anySeason()->selectablePlaceholder(false), Fields::farm()];
    }

    protected function fileName(): string
    {
        return 'farm-accounts';
    }
}
