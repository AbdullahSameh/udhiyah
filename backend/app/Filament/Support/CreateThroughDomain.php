<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Domain\Shared\ActorContext;
use App\Support\Exceptions\UserFacingException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

/** A create page that hands its form to a domain service instead of saving a model. */
abstract class CreateThroughDomain extends CreateRecord
{
    use HandlesDomainErrors;

    /** @param array<string, mixed> $data */
    abstract protected function createWith(ActorContext $actor, array $data): Model;

    /** @param array<string, mixed> $data */
    protected function errorField(UserFacingException $e, array $data): ?string
    {
        return null;
    }

    protected function handleRecordCreation(array $data): Model
    {
        return self::callDomain(
            fn (ActorContext $actor) => $this->createWith($actor, $data),
            (string) $this->form->getStatePath(),
            fn (UserFacingException $e) => $this->errorField($e, $data),
        );
    }
}
