<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Pages;

use App\Domain\Shared\ActorContext;
use App\Domain\Users\UserService;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\CreateThroughDomain;
use App\Support\Exceptions\UserFacingException;
use Illuminate\Database\Eloquent\Model;

class CreateUser extends CreateThroughDomain
{
    protected static string $resource = UserResource::class;

    protected function createWith(ActorContext $actor, array $data): Model
    {
        return app(UserService::class)->create($actor, $data['name'], $data['email'], $data['password'], $data['locale']);
    }

    protected function errorField(UserFacingException $e, array $data): ?string
    {
        return UserForm::ERROR_FIELDS[$e->errorCode()] ?? null;
    }
}
