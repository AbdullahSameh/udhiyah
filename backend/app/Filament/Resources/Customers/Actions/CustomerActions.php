<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Actions;

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerService;
use App\Domain\Shared\ActorContext;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;

class CustomerActions
{
    public const array PHONE_ERRORS = ['invalid_phone' => 'phone', 'phone_required' => 'phone', 'phone_already_registered' => 'phone', 'phone_limit_reached' => 'phone'];

    /** @return list<Action> */
    public static function all(): array
    {
        return [
            DomainAction::make('rename', fn (ActorContext $actor, array $data, Customer $record) => app(CustomerService::class)->rename($actor, $record, $data['name'], $data['reason']))
                ->label(__('Rename'))
                ->fillForm(fn (Customer $record): array => ['name' => $record->name])
                ->schema([
                    TextInput::make('name')->label(__('Name'))->required()->maxLength(CustomerService::MAX_NAME),
                    Fields::reason(),
                ]),
            DomainAction::make('addPhone', fn (ActorContext $actor, array $data, Customer $record) => app(CustomerService::class)->addPhone($actor, $record, $data['phone']), self::PHONE_ERRORS)
                ->label(__('Add a number'))
                ->schema([Fields::phone('phone', __('Mobile number'))->required()])
                ->visible(fn (Customer $record): bool => $record->phones()->count() < CustomerService::MAX_PHONES),
        ];
    }
}
