<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Schemas;

use App\Domain\Customers\CustomerService;
use App\Filament\Support\Fields;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class CustomerForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(__('Name'))->required()->maxLength(CustomerService::MAX_NAME),
            Fields::phone('phone', __('Mobile number'))->required(),
            Fields::phone('second_phone', __('Second mobile number')),
            Fields::notes(),
        ]);
    }
}
