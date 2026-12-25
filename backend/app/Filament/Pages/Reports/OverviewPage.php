<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Domain\Reports\FarmCows;
use App\Domain\Reports\ReportService;
use App\Filament\Reports\ReportColumn;
use App\Filament\Reports\ReportTable;
use App\Filament\Resources\Farms\FarmResource;
use App\Filament\Support\Fields;
use App\Filament\Support\Show;
use BackedEnum;
use Filament\Support\Icons\Heroicon;

class OverviewPage extends ReportPage
{
    protected static ?string $slug = 'reports/overview';

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartPie;

    public static function getNavigationLabel(): string
    {
        return __('Season overview');
    }

    public function tables(): array
    {
        $season = $this->season();
        if ($season === null) {
            return [];
        }
        $overview = app(ReportService::class)->overview($season);
        $sum = fn (string $count): int => array_sum(array_map(fn (FarmCows $f): int => $f->counts->{$count}, $overview->farms));

        return [
            new ReportTable(__('Reservations and groups'), [new ReportColumn('line', __('Line')), new ReportColumn('count', __('Number'))], [
                ['line' => __('Active reservations'), 'count' => $overview->activeReservations],
                ['line' => __('Cancelled reservations'), 'count' => $overview->cancelledReservations],
                ['line' => __('Reservations not in a group yet'), 'count' => $overview->withoutGroup],
                ['line' => __('Booked, in cows'), 'count' => Show::cows($overview->bookedUnits)],
                ['line' => __('Full groups'), 'count' => $overview->fullGroups],
                ['line' => __('Groups with room'), 'count' => $overview->groupsWithRoom],
                ['line' => __('Groups waiting for a cow'), 'count' => $overview->groupsWaitingForCow],
            ]),
            new ReportTable(
                __('Cows from farms'),
                [
                    new ReportColumn('farm', __('Farm')),
                    new ReportColumn('agreed', __('Agreed cows')),
                    new ReportColumn('registered', __('Registered cows')),
                    new ReportColumn('remaining', __('Remaining cows')),
                ],
                array_map(fn (FarmCows $f) => [
                    'farm' => $f->farm->name, 'agreed' => $f->counts->agreed, 'registered' => $f->counts->registered, 'remaining' => $f->counts->remaining,
                ], $overview->farms),
                ['farm' => __('Total'), 'agreed' => $sum('agreed'), 'registered' => $sum('registered'), 'remaining' => $sum('remaining')],
                urls: array_map(fn (FarmCows $f) => FarmResource::getUrl('view', ['record' => $f->farm]), $overview->farms),
            ),
        ];
    }

    protected function filterFields(): array
    {
        return [Fields::anySeason()->selectablePlaceholder(false)];
    }

    protected function fileName(): string
    {
        return 'overview';
    }
}
