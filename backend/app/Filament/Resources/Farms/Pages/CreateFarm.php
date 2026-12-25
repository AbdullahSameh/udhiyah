<?php

declare(strict_types=1);

namespace App\Filament\Resources\Farms\Pages;

use App\Domain\Farms\FarmOwner;
use App\Domain\Farms\FarmService;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\Farms\FarmResource;
use App\Filament\Support\CreateThroughDomain;
use Illuminate\Database\Eloquent\Model;

class CreateFarm extends CreateThroughDomain
{
    protected static string $resource = FarmResource::class;

    protected function createWith(ActorContext $actor, array $data): Model
    {
        $owner = FarmOwner::query()->findOrFail($data['farm_owner_id']);

        return app(FarmService::class)->createFarm($actor, $owner, $data['name'], $data['location'] ?? null, $data['notes'] ?? null);
    }
}
