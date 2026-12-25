<?php

declare(strict_types=1);

namespace App\Filament\Resources\Seasons\Pages;

use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\Seasons\SeasonResource;
use App\Filament\Support\CreateThroughDomain;
use App\Support\Exceptions\UserFacingException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

class CreateSeason extends CreateThroughDomain
{
    protected static string $resource = SeasonResource::class;

    protected function createWith(ActorContext $actor, array $data): Model
    {
        $date = fn (string $field): ?CarbonImmutable => filled($data[$field] ?? null) ? CarbonImmutable::parse($data[$field]) : null;

        return app(SeasonService::class)->create($actor, $data['name'], $data['year'], $date('starts_on'), $date('ends_on'));
    }

    protected function errorField(UserFacingException $e, array $data): ?string
    {
        return $e->errorCode() === 'season_year_taken' ? 'year' : null;
    }
}
