<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Tables;

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerPhone;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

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
}
