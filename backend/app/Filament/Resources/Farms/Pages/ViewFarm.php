<?php

declare(strict_types=1);

namespace App\Filament\Resources\Farms\Pages;

use App\Filament\Resources\Farms\Actions\FarmActions;
use App\Filament\Resources\Farms\FarmResource;
use App\Filament\Resources\Transactions\Widgets\RelatedTransactions;
use App\Filament\Support\RefreshesTogether;
use Filament\Resources\Pages\ViewRecord;

class ViewFarm extends ViewRecord
{
    use RefreshesTogether;

    protected static string $resource = FarmResource::class;

    protected function getHeaderActions(): array
    {
        return FarmActions::all();
    }

    protected function getFooterWidgets(): array
    {
        return [RelatedTransactions::class];
    }
}
