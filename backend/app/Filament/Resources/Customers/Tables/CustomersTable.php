<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Tables;

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerPhone;
use App\Filament\Reports\ReportColumn;
use App\Filament\Reports\ReportTable;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class CustomersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('phones'))
            ->searchable()
            ->searchPlaceholder(fn (): string => __('Name, number or reference'))
            ->searchUsing(fn (Builder $query, string $search) => $query->whereIn('id', Customer::query()->matching($search)->select('id')))
            ->columns([
                TextColumn::make('id')->label(__('Reference'))->sortable()->state(fn (Customer $record): string => $record->reference),
                TextColumn::make('name')->label(__('Name'))->sortable(),
                TextColumn::make('phones')->label(__('Mobile numbers'))->listWithLineBreaks()
                    ->state(fn (Customer $record): array => $record->phones->sortByDesc('is_primary')->map(fn (CustomerPhone $phone) => $phone->local())->values()->all()),
            ])
            ->recordActions([ViewAction::make()]);
    }

    /** @param Collection<int, Customer> $customers */
    public static function export(Collection $customers): ReportTable
    {
        return new ReportTable(__('customers'), [
            new ReportColumn('reference', __('Reference')),
            new ReportColumn('name', __('Name')),
            new ReportColumn('phone', __('Mobile number')),
            new ReportColumn('second_phone', __('Second mobile number')),
            new ReportColumn('notes', __('Notes')),
        ], array_values($customers->map(function (Customer $customer): array {
            [$main, $second] = [...$customer->phones->sortByDesc('is_primary')->map(fn (CustomerPhone $phone) => $phone->local())->values(), null, null];

            return ['reference' => $customer->reference, 'name' => $customer->name, 'phone' => $main, 'second_phone' => $second, 'notes' => $customer->notes];
        })->all()));
    }
}
