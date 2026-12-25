<?php

declare(strict_types=1);

namespace App\Filament\Resources\FarmOrders\Pages;

use App\Filament\Resources\FarmOrders\FarmOrderResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListFarmOrders extends ListRecords
{
    protected static string $resource = FarmOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
