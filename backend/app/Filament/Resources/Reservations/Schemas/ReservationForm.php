<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reservations\Schemas;

use App\Domain\Customers\CustomerService;
use App\Domain\Reservations\ReservationService;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\Customers\Actions\CustomerActions;
use App\Filament\Support\Fields;
use App\Filament\Support\HandlesDomainErrors;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class ReservationForm
{
    use HandlesDomainErrors;

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Fields::season(),
            Fields::customer()->required()
                ->createOptionForm([
                    TextInput::make('name')->label(__('Name'))->required()->maxLength(CustomerService::MAX_NAME),
                    Fields::phone('phone', __('Mobile number'))->required(),
                ])
                ->createOptionUsing(fn (array $data, Schema $schema): int => self::callDomain(
                    fn (ActorContext $actor) => app(CustomerService::class)->create($actor, $data['name'], [$data['phone']])->id,
                    (string) $schema->getStatePath(),
                    CustomerActions::PHONE_ERRORS,
                )),
            Fields::share(),
            self::beneficiary(),
            Fields::notes(),
        ]);
    }

    public static function beneficiary(): TextInput
    {
        return TextInput::make('beneficiary_name')->label(__('On behalf of'))->maxLength(ReservationService::MAX_BENEFICIARY)
            ->helperText(__('Leave it empty when the customer books for themselves.'));
    }
}
