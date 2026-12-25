<?php

declare(strict_types=1);

namespace App\Filament\Resources\Transactions\Schemas;

use App\Domain\Finance\AllocationService;
use App\Domain\Finance\FinancialTransaction;
use App\Filament\Reports\TransactionRows;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Farms\FarmResource;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Filament\Support\Show;
use Closure;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class TransactionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Transaction'))->columns(3)->columnSpanFull()->components([
                TextEntry::make('reference')->label(__('Reference')),
                TextEntry::make('type')->label(__('Type'))->badge()->color('gray')->state(fn (FinancialTransaction $record): string => Show::transactionType($record->type)),
                TextEntry::make('occurred_on')->label(__('Date'))->date('Y-m-d'),
                TextEntry::make('amount')->label(__('Amount'))->weight('bold')
                    ->state(fn (FinancialTransaction $record): string => Show::money($record->amount))
                    ->helperText(fn (FinancialTransaction $record): string => Show::direction($record->direction)),
                TextEntry::make('unallocated')->label(__('On no reservation or order'))->state(fn (FinancialTransaction $record): string => Show::money($record->unallocated()))
                    ->visible(fn (FinancialTransaction $record): bool => app(AllocationService::class)->isChangeable($record)),
                TextEntry::make('account')->label(__('Account'))->state(TransactionRows::account(...)),
                self::optional('method', __('Payment method'), fn (FinancialTransaction $record): ?string => $record->method === null ? null : Show::paymentMethod($record->method)),
                self::optional('customer', __('Customer'), fn (FinancialTransaction $record): ?string => $record->customer?->name)
                    ->url(fn (FinancialTransaction $record): ?string => $record->customer === null ? null : CustomerResource::getUrl('view', ['record' => $record->customer])),
                self::optional('paid_by_note', __('Who handed it over'), fn (FinancialTransaction $record): ?string => $record->paid_by_note),
                self::optional('farm', __('Farm'), fn (FinancialTransaction $record): ?string => $record->farm?->name)
                    ->url(fn (FinancialTransaction $record): ?string => $record->farm === null ? null : FarmResource::getUrl('view', ['record' => $record->farm])),
                self::optional('category', __('Kind of expense'), fn (FinancialTransaction $record): ?string => $record->outflow_category === null ? null : Show::outflowCategory($record->outflow_category)),
                self::optional('payee', __('Paid to'), fn (FinancialTransaction $record): ?string => $record->payee_text),
                self::optional('external_ref', __('Number on the receipt'), fn (FinancialTransaction $record): ?string => $record->external_ref),
                TextEntry::make('season.name')->label(__('Season')),
                TextEntry::make('postedBy.name')->label(__('Recorded by'))
                    ->helperText(fn (FinancialTransaction $record): ?string => Show::dateTime($record->posted_at)),
                self::optional('reason', __('Reason'), fn (FinancialTransaction $record): ?string => $record->reason)->columnSpanFull(),
            ]),
            Section::make(__('Corrections'))->columns(3)->columnSpanFull()
                ->visible(fn (FinancialTransaction $record): bool => ($record->reversedBy ?? $record->correctedBy ?? $record->reverses ?? $record->correctionOf) !== null)
                ->components([
                    self::link('reversed_by', __('Reversed by'), fn (FinancialTransaction $record) => $record->reversedBy),
                    self::link('corrected_by', __('Replaced by'), fn (FinancialTransaction $record) => $record->correctedBy),
                    self::link('reverses', __('Reverses'), fn (FinancialTransaction $record) => $record->reverses),
                    self::link('correction_of', __('Replaces'), fn (FinancialTransaction $record) => $record->correctionOf),
                ]),
        ]);
    }

    /** Most of these say nothing about most types, so an empty one isn't shown. */
    private static function optional(string $name, string $label, Closure $state): TextEntry
    {
        return TextEntry::make($name)->label($label)->state($state)->visible(fn (FinancialTransaction $record): bool => filled($state($record)));
    }

    /** @param Closure(FinancialTransaction): ?FinancialTransaction $other */
    private static function link(string $name, string $label, Closure $other): TextEntry
    {
        return self::optional($name, $label, fn (FinancialTransaction $record): ?string => $other($record)?->reference)
            ->color('primary')
            ->url(function (FinancialTransaction $record) use ($other): ?string {
                $tx = $other($record);

                return $tx === null ? null : TransactionResource::getUrl('view', ['record' => $tx]);
            });
    }
}
