<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reservations\Pages;

use App\Filament\Resources\Reservations\Actions\ReservationActions;
use App\Filament\Resources\Reservations\ReservationResource;
use App\Filament\Support\RefreshesTogether;
use Filament\Resources\Pages\ViewRecord;

class ViewReservation extends ViewRecord
{
    use RefreshesTogether;

    protected static string $resource = ReservationResource::class;

    protected function getHeaderActions(): array
    {
        return ReservationActions::all();
    }
}
