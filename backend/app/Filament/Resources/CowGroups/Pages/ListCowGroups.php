<?php

declare(strict_types=1);

namespace App\Filament\Resources\CowGroups\Pages;

use App\Filament\Resources\CowGroups\CowGroupResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCowGroups extends ListRecords
{
    protected static string $resource = CowGroupResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
