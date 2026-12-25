<?php

declare(strict_types=1);

namespace App\Filament\Resources\FarmOrders\Schemas;

use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmService;
use App\Filament\Support\Fields;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;

class FarmOrderForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Fields::season(),
            Select::make('farm_id')->label(__('Farm'))->required()->searchable()
                ->options(fn (): array => Farm::query()->orderBy('name')->pluck('name', 'id')->all()),
            Fields::integer('agreed_count', __('Number of cows'), 1, FarmService::MAX_AGREED_COUNT),
            Fields::notes(),
        ]);
    }
}
