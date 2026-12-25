<?php

declare(strict_types=1);

namespace App\Filament\Resources\Farms\Schemas;

use App\Filament\Support\BalanceLines;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class FarmInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Farm'))->columns(3)->columnSpanFull()->components([
                TextEntry::make('name')->label(__('Name')),
                TextEntry::make('owner.name')->label(__('Farm owner')),
                TextEntry::make('owner.phone')->label(__('Phone'))->placeholder('—'),
                TextEntry::make('location')->label(__('Location'))->placeholder('—'),
                TextEntry::make('notes')->label(__('Notes'))->placeholder('—')->columnSpan(2),
            ]),
            BalanceLines::farm(),
        ]);
    }
}
