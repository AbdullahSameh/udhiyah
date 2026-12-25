<?php

declare(strict_types=1);

namespace App\Filament\Resources\FinancialAccounts\Pages;

use App\Domain\Finance\AccountKind;
use App\Domain\Finance\AccountService;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\FinancialAccounts\FinancialAccountResource;
use App\Filament\Support\CreateThroughDomain;
use App\Support\Exceptions\UserFacingException;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

class CreateFinancialAccount extends CreateThroughDomain
{
    protected static string $resource = FinancialAccountResource::class;

    protected function createWith(ActorContext $actor, array $data): Model
    {
        return app(AccountService::class)->create(
            $actor,
            $data['name'],
            AccountKind::from($data['kind']),
            Money::parseNonNegative((string) $data['opening_balance']),
            CarbonImmutable::parse($data['opening_balance_on']),
        );
    }

    protected function errorField(UserFacingException $e, array $data): ?string
    {
        return $e->errorCode() === 'account_name_taken' ? 'name' : null;
    }
}
