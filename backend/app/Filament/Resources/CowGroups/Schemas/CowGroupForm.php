<?php

declare(strict_types=1);

namespace App\Filament\Resources\CowGroups\Schemas;

use App\Filament\Support\Fields;
use Filament\Schemas\Schema;

class CowGroupForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Fields::season(),
            Fields::notes(),
        ]);
    }
}
