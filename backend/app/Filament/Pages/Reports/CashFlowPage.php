<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Domain\Customers\Customer;
use App\Domain\Farms\Farm;
use App\Domain\Finance\BalanceService;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\PaymentMethod;
use App\Domain\Reports\CashFlowFilter;
use App\Domain\Reports\ReportService;
use App\Filament\Reports\ReportColumn;
use App\Filament\Reports\ReportTable;
use App\Filament\Support\Fields;
use App\Filament\Support\Show;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;

class CashFlowPage extends ReportPage
{
    protected static ?string $slug = 'reports/cash-flow';

    protected static ?int $navigationSort = 5;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsUpDown;

    public static function getNavigationLabel(): string
    {
        return __('Cash flow');
    }

    public function tables(): array
    {
        $date = fn (string $name): ?CarbonImmutable => $this->filter($name) === null ? null : CarbonImmutable::parse((string) $this->filter($name));
        $flow = app(ReportService::class)->cashFlow(new CashFlowFilter(
            $this->season(),
            $date('from'),
            $date('to'),
            FinancialAccount::query()->find($this->filter('account_id')),
            PaymentMethod::tryFrom((string) $this->filter('method')),
            Customer::query()->find($this->filter('customer_id')),
            Farm::query()->find($this->filter('farm_id')),
        ));
        $accounts = FinancialAccount::query()->orderBy('name')->get();
        $balances = app(BalanceService::class)->accounts(array_values($accounts->map(fn (FinancialAccount $a) => $a->id)->all()));

        return [
            new ReportTable(__('Cash flow'), [new ReportColumn('line', __('Line')), new ReportColumn('amount', __('Amount'), true)], [
                ['line' => __('Received from customers'), 'amount' => $flow->customerPayments],
                ['line' => __('Refunded to customers'), 'amount' => $flow->customerRefunds],
                ['line' => __('Paid to farms'), 'amount' => $flow->farmPayments],
                ['line' => __('Paid to the butcher'), 'amount' => $flow->slaughtering],
                ['line' => __('Other expenses'), 'amount' => $flow->otherOutflows],
                ['line' => __('Total in'), 'amount' => $flow->inflow()],
                ['line' => __('Total out'), 'amount' => $flow->outflow()],
            ], ['line' => __('Net cash flow (not profit)'), 'amount' => $flow->net()]),
            new ReportTable(
                __('Account balances now, all seasons'),
                [new ReportColumn('account', __('Account')), new ReportColumn('balance', __('Balance'), true)],
                array_values($accounts->map(fn (FinancialAccount $a) => ['account' => $a->name, 'balance' => $balances[$a->id]])->all()),
            ),
        ];
    }

    protected function filterFields(): array
    {
        return [
            Fields::anySeason()->placeholder(__('All seasons')),
            DatePicker::make('from')->label(__('From date')),
            DatePicker::make('to')->label(__('To date')),
            Select::make('account_id')->label(__('Account'))->options(fn (): array => FinancialAccount::query()->orderBy('name')->pluck('name', 'id')->all()),
            Select::make('method')->label(__('Payment method'))->options(Show::paymentMethods(...)),
            Fields::customer(),
            Fields::farm(),
        ];
    }

    protected function fileName(): string
    {
        return 'cash-flow';
    }
}
