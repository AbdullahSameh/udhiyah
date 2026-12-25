<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Resources\Customers\Actions\CustomerActions;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Transactions\Widgets\RelatedTransactions;
use App\Filament\Support\RefreshesTogether;
use Filament\Resources\Pages\ViewRecord;

class ViewCustomer extends ViewRecord
{
    use RefreshesTogether;

    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return CustomerActions::all();
    }

    protected function getFooterWidgets(): array
    {
        return [RelatedTransactions::class];
    }
}
