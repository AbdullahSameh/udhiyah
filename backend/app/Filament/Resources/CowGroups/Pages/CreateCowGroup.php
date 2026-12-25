<?php

declare(strict_types=1);

namespace App\Filament\Resources\CowGroups\Pages;

use App\Domain\Groups\GroupAllocationService;
use App\Domain\Seasons\Season;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\CowGroups\CowGroupResource;
use App\Filament\Support\CreateThroughDomain;
use Illuminate\Database\Eloquent\Model;

class CreateCowGroup extends CreateThroughDomain
{
    protected static string $resource = CowGroupResource::class;

    protected function createWith(ActorContext $actor, array $data): Model
    {
        return app(GroupAllocationService::class)->createGroup($actor, Season::query()->findOrFail($data['season_id']), $data['notes'] ?? null);
    }
}
