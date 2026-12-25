<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reservations\Pages;

use App\Domain\Customers\Customer;
use App\Domain\Reservations\ReservationService;
use App\Domain\Seasons\Season;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\Reservations\ReservationResource;
use App\Filament\Support\CreateThroughDomain;
use App\Support\ShareFraction;
use Illuminate\Database\Eloquent\Model;

class CreateReservation extends CreateThroughDomain
{
    protected static string $resource = ReservationResource::class;

    protected function createWith(ActorContext $actor, array $data): Model
    {
        return app(ReservationService::class)->create(
            $actor,
            Season::query()->findOrFail($data['season_id']),
            Customer::query()->findOrFail($data['customer_id']),
            ShareFraction::parse($data['share']),
            $data['beneficiary_name'] ?? null,
            $data['notes'] ?? null,
        );
    }
}
