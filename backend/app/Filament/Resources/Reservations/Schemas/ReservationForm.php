<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reservations\Schemas;

use App\Domain\Customers\Customer;
use App\Domain\Customers\CustomerService;
use App\Domain\Reservations\ReservationService;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\Customers\Actions\CustomerActions;
use App\Filament\Support\Fields;
use App\Filament\Support\HandlesDomainErrors;
use App\Filament\Support\Show;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class ReservationForm
{
    use HandlesDomainErrors;

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Fields::season(),
            Select::make('customer_id')->label(__('Customer'))->required()->searchable()
                ->searchPrompt(fn (): string => __('Name, number or reference'))
                ->getSearchResultsUsing(fn (string $search): array => Customer::query()->matching($search)->with('primaryPhone')->orderBy('name')->limit(20)->get()
                    ->mapWithKeys(fn (Customer $customer) => [$customer->id => self::customerLabel($customer)])->all())
                ->getOptionLabelUsing(function (mixed $value): ?string {
                    $customer = Customer::query()->find($value);

                    return $customer === null ? null : self::customerLabel($customer);
                })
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
            TextInput::make('beneficiary_name')->label(__('On behalf of'))->maxLength(ReservationService::MAX_BENEFICIARY)
                ->helperText(__('Leave it empty when the customer books for themselves.')),
            Fields::notes(),
        ]);
    }

    private static function customerLabel(Customer $customer): string
    {
        return Show::join($customer->name, $customer->primaryPhone?->local(), $customer->reference);
    }
}
