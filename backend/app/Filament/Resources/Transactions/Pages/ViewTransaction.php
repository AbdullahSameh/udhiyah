<?php

declare(strict_types=1);

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Resources\Transactions\Actions\TransactionActions;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Filament\Support\RefreshesTogether;
use Filament\Resources\Pages\ViewRecord;

class ViewTransaction extends ViewRecord
{
    use RefreshesTogether;

    protected static string $resource = TransactionResource::class;

    protected function getHeaderActions(): array
    {
        return TransactionActions::change();
    }
}
