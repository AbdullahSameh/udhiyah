<?php

declare(strict_types=1);

namespace App\Filament\Resources\Seasons\Pages;

use App\Filament\Resources\Seasons\Actions\SeasonActions;
use App\Filament\Resources\Seasons\SeasonResource;
use App\Filament\Support\RefreshesTogether;
use Filament\Resources\Pages\ViewRecord;

class ViewSeason extends ViewRecord
{
    use RefreshesTogether;

    protected static string $resource = SeasonResource::class;

    protected function getHeaderActions(): array
    {
        return SeasonActions::all();
    }
}
