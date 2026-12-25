<?php

declare(strict_types=1);

namespace App\Filament\Resources\FinancialAccounts\Pages;

use App\Filament\Resources\FinancialAccounts\Actions\FinancialAccountActions;
use App\Filament\Resources\FinancialAccounts\FinancialAccountResource;
use App\Filament\Resources\Transactions\Widgets\RelatedTransactions;
use App\Filament\Support\RefreshesTogether;
use Filament\Resources\Pages\ViewRecord;

class ViewFinancialAccount extends ViewRecord
{
    use RefreshesTogether;

    protected static string $resource = FinancialAccountResource::class;

    protected function getHeaderActions(): array
    {
        return FinancialAccountActions::all();
    }

    protected function getFooterWidgets(): array
    {
        return [RelatedTransactions::class];
    }
}
