<?php

declare(strict_types=1);

namespace App\Filament\Resources\CowGroups\Pages;

use App\Filament\Resources\CowGroups\Actions\CowGroupActions;
use App\Filament\Resources\CowGroups\CowGroupResource;
use App\Filament\Support\RefreshesTogether;
use Filament\Resources\Pages\ViewRecord;

class ViewCowGroup extends ViewRecord
{
    use RefreshesTogether;

    protected static string $resource = CowGroupResource::class;

    protected function getHeaderActions(): array
    {
        return CowGroupActions::all();
    }
}
