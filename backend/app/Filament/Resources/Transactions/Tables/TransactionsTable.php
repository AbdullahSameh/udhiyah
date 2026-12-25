<?php

declare(strict_types=1);

namespace App\Filament\Resources\Transactions\Tables;

use App\Domain\Customers\Customer;
use App\Domain\Finance\Direction;
use App\Domain\Finance\FinancialAccount;
use App\Domain\Finance\FinancialTransaction;
use App\Domain\Finance\TransactionType;
use App\Domain\Seasons\Season;
use App\Filament\Reports\TransactionRows;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Filament\Support\Fields;
use App\Filament\Support\Show;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class TransactionsTable
{
    public static function configure(Table $table): Table
    {
        return self::list($table)
            ->searchable()
            ->searchPlaceholder(fn (): string => __('Name, number or reference'))
            ->searchUsing(function (Builder $query, string $search): void {
                $tx = FinancialTransaction::findByReference($search);
                $like = '%'.addcslashes($search, '%_\\').'%';
                $tx !== null ? $query->whereKey($tx->id) : $query->where(fn (Builder $any) => $any
                    ->whereIn('customer_id', Customer::query()->matching($search)->select('id'))
                    ->orWhereRelation('farm', 'name', 'ilike', $like)
                    ->orWhere('payee_text', 'ilike', $like)
                    ->orWhere('external_ref', 'ilike', $like));
            })
            ->filters([
                SelectFilter::make('season_id')->label(__('Season'))->default(Fields::currentSeasonId(...))
                    ->options(fn (): array => Season::query()->orderByDesc('year')->pluck('name', 'id')->all()),
                SelectFilter::make('type')->label(__('Type'))->options(fn (): array => collect(TransactionType::cases())
                    ->mapWithKeys(fn (TransactionType $type) => [$type->value => Show::transactionType($type)])->all()),
                SelectFilter::make('account_id')->label(__('Account'))
                    ->options(fn (): array => FinancialAccount::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(function (Builder $query, array $data): void {
                        /** @var Builder<FinancialTransaction> $query */
                        $account = FinancialAccount::query()->find($data['value'] ?? null);
                        $account === null ? null : $query->about($account);
                    }),
                SelectFilter::make('method')->label(__('Payment method'))->options(Show::paymentMethods(...)),
                Filter::make('occurred_on')->label(__('Date'))
                    ->schema([DatePicker::make('from')->label(__('From date')), DatePicker::make('to')->label(__('To date'))])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $from) => $q->where('occurred_on', '>=', $from))
                        ->when($data['to'] ?? null, fn (Builder $q, string $to) => $q->where('occurred_on', '<=', $to)))
                    ->indicateUsing(fn (array $data): array => array_filter([
                        'from' => isset($data['from']) ? __('From date').': '.$data['from'] : null,
                        'to' => isset($data['to']) ? __('To date').': '.$data['to'] : null,
                    ])),
            ]);
    }

    /** The columns and the link to each transaction, also for the list under another record. */
    public static function list(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(TransactionRows::RELATIONS))
            ->emptyStateHeading(__('Nothing here yet'))
            ->columns([
                TextColumn::make('id')->label(__('Reference'))->sortable()->state(fn (FinancialTransaction $record): string => $record->reference),
                TextColumn::make('occurred_on')->label(__('Date'))->date('Y-m-d')->sortable(),
                TextColumn::make('type')->label(__('Type'))->badge()->color('gray')->state(fn (FinancialTransaction $record): string => Show::transactionType($record->type)),
                TextColumn::make('party')->label(__('From or to'))->state(TransactionRows::party(...))->placeholder('—'),
                TextColumn::make('amount')->label(__('Amount'))->state(fn (FinancialTransaction $record): string => Show::money($record->amount))
                    ->description(fn (FinancialTransaction $record): string => Show::direction($record->direction))
                    ->color(fn (FinancialTransaction $record): string => match ($record->direction) {
                        Direction::In => 'success',
                        Direction::Out => 'danger',
                        Direction::Internal => 'gray',
                    }),
                TextColumn::make('account')->label(__('Account'))->state(TransactionRows::account(...)),
                TextColumn::make('method')->label(__('Payment method'))->placeholder('—')
                    ->state(fn (FinancialTransaction $record): ?string => $record->method === null ? null : Show::paymentMethod($record->method)),
                TextColumn::make('link')->label(__('Correction'))->placeholder('—')->state(TransactionRows::linkText(...))
                    ->color(fn (FinancialTransaction $record): string => $record->isReversed() ? 'danger' : 'gray')
                    ->url(function (FinancialTransaction $record): ?string {
                        $other = TransactionRows::linked($record);

                        return $other === null ? null : TransactionResource::getUrl('view', ['record' => $other]);
                    }),
                TextColumn::make('external_ref')->label(__('Number on the receipt'))->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('season.name')->label(__('Season'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordUrl(fn (FinancialTransaction $record): string => TransactionResource::getUrl('view', ['record' => $record]))
            ->recordActions([ViewAction::make()->url(fn (FinancialTransaction $record): string => TransactionResource::getUrl('view', ['record' => $record]))]);
    }
}
