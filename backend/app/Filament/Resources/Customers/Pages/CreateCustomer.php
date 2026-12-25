<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Pages;

use App\Domain\Customers\CustomerService;
use App\Domain\Customers\Exceptions\InvalidPhone;
use App\Domain\Customers\Exceptions\PhoneAlreadyRegistered;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Support\CreateThroughDomain;
use App\Support\Exceptions\UserFacingException;
use App\Support\Phone\PhoneNormalizer;
use Illuminate\Database\Eloquent\Model;

class CreateCustomer extends CreateThroughDomain
{
    protected static string $resource = CustomerResource::class;

    protected function createWith(ActorContext $actor, array $data): Model
    {
        $phones = array_values(array_filter([$data['phone'], $data['second_phone'] ?? null], filled(...)));

        return app(CustomerService::class)->create($actor, $data['name'], $phones, $data['notes'] ?? null);
    }

    /** The error belongs to the number it is about. */
    protected function errorField(UserFacingException $e, array $data): ?string
    {
        $second = (string) ($data['second_phone'] ?? '');

        return match (true) {
            $e instanceof InvalidPhone => $second !== '' && $e->context()['value'] === $second ? 'second_phone' : 'phone',
            $e instanceof PhoneAlreadyRegistered => $e->e164 !== null && $e->e164 === PhoneNormalizer::normalize($second)->e164 ? 'second_phone' : 'phone',
            default => null,
        };
    }
}
