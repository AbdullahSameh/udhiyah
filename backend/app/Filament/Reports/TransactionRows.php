<?php

declare(strict_types=1);

namespace App\Filament\Reports;

use App\Domain\Finance\FinancialTransaction;
use App\Filament\Support\Show;
use Illuminate\Database\Eloquent\Collection;

/** How a transaction is described in a list, on the screen and in Excel. */
final class TransactionRows
{
    /** What the descriptions below read. */
    public const array RELATIONS = ['season', 'account', 'toAccount', 'customer', 'farm', 'reversedBy', 'reverses', 'correctionOf'];

    /** @param Collection<int, FinancialTransaction> $transactions */
    public static function table(Collection $transactions): ReportTable
    {
        return new ReportTable(__('transactions'), [
            new ReportColumn('reference', __('Reference')),
            new ReportColumn('date', __('Date')),
            new ReportColumn('type', __('Type')),
            new ReportColumn('direction', __('Direction')),
            new ReportColumn('amount', __('Amount'), true),
            new ReportColumn('account', __('Account')),
            new ReportColumn('method', __('Payment method')),
            new ReportColumn('party', __('From or to')),
            new ReportColumn('external_ref', __('Number on the receipt')),
            new ReportColumn('reason', __('Reason')),
            new ReportColumn('link', __('Correction')),
        ], array_values($transactions->loadMissing(self::RELATIONS)->map(fn (FinancialTransaction $tx) => [
            'reference' => $tx->reference,
            'date' => $tx->occurred_on->toDateString(),
            'type' => Show::transactionType($tx->type),
            'direction' => Show::direction($tx->direction),
            'amount' => $tx->amount,
            'account' => self::account($tx),
            'method' => $tx->method === null ? null : Show::paymentMethod($tx->method),
            'party' => self::party($tx),
            'external_ref' => $tx->external_ref,
            'reason' => $tx->reason,
            'link' => self::linkText($tx),
        ])->all()));
    }

    public static function account(FinancialTransaction $tx): string
    {
        return $tx->toAccount === null ? $tx->account->name : Show::change($tx->account->name, $tx->toAccount->name);
    }

    /** Who paid or got the money. */
    public static function party(FinancialTransaction $tx): ?string
    {
        return $tx->customer->name ?? $tx->farm->name ?? $tx->payee_text ?? ($tx->outflow_category === null ? null : Show::outflowCategory($tx->outflow_category));
    }

    /** The other transaction someone has to know about when reading this one. */
    public static function linked(FinancialTransaction $tx): ?FinancialTransaction
    {
        return $tx->reversedBy ?? $tx->reverses ?? $tx->correctionOf;
    }

    public static function linkText(FinancialTransaction $tx): ?string
    {
        return match (true) {
            $tx->reversedBy !== null => __('Reversed by :reference', ['reference' => $tx->reversedBy->reference]),
            $tx->reverses !== null => __('Reverses :reference', ['reference' => $tx->reverses->reference]),
            $tx->correctionOf !== null => __('Corrects :reference', ['reference' => $tx->correctionOf->reference]),
            default => null,
        };
    }
}
