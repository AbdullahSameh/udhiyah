<?php

declare(strict_types=1);

namespace App\Filament\Resources\FarmOrders\Pages;

use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmService;
use App\Domain\Seasons\Season;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\FarmOrders\FarmOrderResource;
use App\Filament\Support\CreateThroughDomain;
use Illuminate\Database\Eloquent\Model;

class CreateFarmOrder extends CreateThroughDomain
{
    protected static string $resource = FarmOrderResource::class;

    protected function createWith(ActorContext $actor, array $data): Model
    {
        $season = Season::query()->findOrFail($data['season_id']);
        $farm = Farm::query()->findOrFail($data['farm_id']);

        return app(FarmService::class)->createOrder($actor, $season, $farm, $data['agreed_count'], $data['notes'] ?? null);
    }
}
