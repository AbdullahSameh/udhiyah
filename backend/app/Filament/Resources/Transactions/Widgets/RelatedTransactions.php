<?php

declare(strict_types=1);

namespace App\Filament\Resources\Transactions\Widgets;

use App\Domain\Farms\FarmOrder;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Reservations\Reservation;
use App\Filament\Resources\Transactions\Tables\TransactionsTable;
use App\Filament\Support\RefreshesTogether;
use App\Filament\Support\Show;
use App\Support\Money;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;

/**
 * The transactions of a reservation, farm order, customer, farm or account, under its page. A widget and not a relation
 * manager: a transfer points to its accounts with two columns, and an order also gets money through its installments.
 */
class RelatedTransactions extends TableWidget
{
    use RefreshesTogether;

    public Model $record;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        $record = $this->record;
        $table = TransactionsTable::list($table)
            ->heading(Str::ucfirst(__('transactions')))
            ->query(fn (): Builder => FinancialTransaction::query()->about($record));
        if (! $record instanceof Reservation && ! $record instanceof FarmOrder) {
            return $table;
        }

        // One payment can cover several reservations: say how much of it is for this one.
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['activeAllocations' => function (Relation $allocations) use ($record): void {
                /** @var HasMany<PaymentAllocation, FinancialTransaction> $allocations */
                $allocations->forTarget($record);
            }]))
            ->pushColumns([
                TextColumn::make('part')->label(__('Of it for this one'))->weight('bold')
                    ->state(fn (FinancialTransaction $record): string => Show::money(Money::sum($record->activeAllocations->map(fn (PaymentAllocation $a) => $a->amount)))),
            ]);
    }
}
