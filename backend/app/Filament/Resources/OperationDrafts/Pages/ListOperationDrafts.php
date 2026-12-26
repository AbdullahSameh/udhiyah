<?php

declare(strict_types=1);

namespace App\Filament\Resources\OperationDrafts\Pages;

use App\Filament\Resources\OperationDrafts\OperationDraftResource;
use Filament\Resources\Pages\ListRecords;

class ListOperationDrafts extends ListRecords
{
    protected static string $resource = OperationDraftResource::class;
}
