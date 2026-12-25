<?php

declare(strict_types=1);

namespace App\Filament\Resources\Seasons\Schemas;

use App\Filament\Support\Fields;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class SeasonForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(__('Name'))->required()->maxLength(100),
            Fields::integer('year', __('Year'), 2000, 2100),
            DatePicker::make('starts_on')->label(__('Starts on')),
            DatePicker::make('ends_on')->label(__('Ends on'))->afterOrEqual('starts_on'),
        ]);
    }
}
