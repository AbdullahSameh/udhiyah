<?php

declare(strict_types=1);

namespace App\Filament\Resources\FarmOrders\Pages;

use App\Filament\Resources\FarmOrders\Actions\FarmOrderActions;
use App\Filament\Resources\FarmOrders\FarmOrderResource;
use App\Filament\Resources\Transactions\Widgets\RelatedTransactions;
use App\Filament\Support\RefreshesTogether;
use Filament\Resources\Pages\ViewRecord;

class ViewFarmOrder extends ViewRecord
{
    use RefreshesTogether;

    protected static string $resource = FarmOrderResource::class;

    protected function getHeaderActions(): array
    {
        return FarmOrderActions::all();
    }

    protected function getFooterWidgets(): array
    {
        return [RelatedTransactions::class];
    }
}
