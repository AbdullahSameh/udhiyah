<?php

declare(strict_types=1);

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Reports\ExcelExport;
use App\Filament\Reports\TransactionRows;
use App\Filament\Resources\Transactions\Actions\TransactionActions;
use App\Filament\Resources\Transactions\TransactionResource;
use Filament\Resources\Pages\ListRecords;

class ListTransactions extends ListRecords
{
    protected static string $resource = TransactionResource::class;

    protected function getHeaderActions(): array
    {
        return [...TransactionActions::record(), ExcelExport::tableAction('transactions', TransactionRows::table(...))];
    }
}
