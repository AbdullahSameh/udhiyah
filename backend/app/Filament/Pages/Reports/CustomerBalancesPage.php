<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Domain\Customers\Customer;
use App\Domain\Reports\CustomerCredit;
use App\Domain\Reports\ReportService;
use App\Filament\Reports\ReportColumn;
use App\Filament\Reports\ReportTable;
use App\Filament\Reports\ReservationRows;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Support\Fields;
use BackedEnum;
use Filament\Forms\Components\Toggle;
use Filament\Support\Icons\Heroicon;

class CustomerBalancesPage extends ReportPage
{
    protected static ?string $slug = 'reports/customers';

    protected static ?int $navigationSort = 2;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    public static function getNavigationLabel(): string
    {
        return __('Customer balances');
    }

    public function tables(): array
    {
        $season = $this->season();
        if ($season === null) {
            return [];
        }
        $report = app(ReportService::class)->customerBalances($season, Customer::query()->find($this->filter('customer_id')));
        $summary = $this->filter('only_owing') ? $report->owingSummary() : $report->summary;
        $notFinal = $summary->notFinalCount();
        $report->credits === [] || Customer::query()->getModel()->newCollection(array_map(fn (CustomerCredit $c) => $c->customer, $report->credits))->loadMissing('primaryPhone');

        return [
            new ReportTable(
                __('What customers owe'),
                ReservationRows::columns(),
                ReservationRows::rows($summary->reservations),
                [
                    'reference' => __('Total'),
                    'cow_share' => self::sum($summary->hasFinal(), $summary->cowShare()),
                    'slaughter_fee' => self::sum($summary->hasFinal(), $summary->slaughterFee()),
                    'total' => self::sum($summary->hasFinal(), $summary->total()),
                    'paid' => $summary->netPaid(),
                    'kept' => $summary->kept(),
                    'remaining' => self::sum($summary->hasFinal(), $summary->remaining()),
                    'overpaid' => self::sum($summary->hasFinal(), $summary->overpaid()->plus($summary->creditOnCancelled())),
                ],
                $notFinal === 0 ? null : __('Reservations without a final amount, not in the total: :count', ['count' => $notFinal]),
                ReservationRows::urls($summary->reservations),
            ),
            new ReportTable(
                __('Paid but on no reservation'),
                [new ReportColumn('customer', __('Customer')), new ReportColumn('phone', __('Mobile number')), new ReportColumn('amount', __('Amount'), true)],
                array_map(fn (CustomerCredit $c) => ['customer' => $c->customer->name, 'phone' => $c->customer->primaryPhone?->local(), 'amount' => $c->amount], $report->credits),
                ['customer' => __('Total'), 'amount' => $report->summary->unallocatedCredit],
                urls: array_map(fn (CustomerCredit $c) => CustomerResource::getUrl('view', ['record' => $c->customer]), $report->credits),
            ),
        ];
    }

    protected function filterFields(): array
    {
        return [
            Fields::anySeason()->selectablePlaceholder(false),
            Fields::customer(),
            Toggle::make('only_owing')->label(__('Only who has not paid in full'))->inline(false),
        ];
    }

    protected function fileName(): string
    {
        return 'customer-balances';
    }
}
