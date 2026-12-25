<?php

declare(strict_types=1);

namespace App\Filament\Resources\FarmOrders\Schemas;

use App\Domain\Farms\FarmService;
use App\Filament\Support\Fields;
use Filament\Schemas\Schema;

class FarmOrderForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Fields::season(),
            Fields::farm()->required(),
            Fields::integer('agreed_count', __('Number of cows'), 1, FarmService::MAX_AGREED_COUNT),
            Fields::notes(),
        ]);
    }
}
