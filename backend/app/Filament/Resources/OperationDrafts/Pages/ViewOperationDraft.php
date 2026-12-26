<?php

declare(strict_types=1);

namespace App\Filament\Resources\OperationDrafts\Pages;

use App\Filament\Resources\OperationDrafts\Actions\DraftActions;
use App\Filament\Resources\OperationDrafts\OperationDraftResource;
use App\Filament\Support\RefreshesTogether;
use Filament\Resources\Pages\ViewRecord;

class ViewOperationDraft extends ViewRecord
{
    use RefreshesTogether;

    protected static string $resource = OperationDraftResource::class;

    protected function getHeaderActions(): array
    {
        return DraftActions::all();
    }
}
