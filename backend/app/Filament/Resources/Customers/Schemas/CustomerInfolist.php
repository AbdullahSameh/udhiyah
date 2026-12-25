<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Schemas;

use App\Domain\Customers\Customer;
use App\Filament\Support\BalanceLines;
use App\Filament\Support\Show;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class CustomerInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Customer'))->columns(3)->columnSpanFull()->components([
                TextEntry::make('reference')->label(__('Reference')),
                TextEntry::make('name')->label(__('Name')),
                TextEntry::make('phone')->label(__('Mobile number'))->state(fn (Customer $record): ?string => $record->primaryPhone?->local()),
                TextEntry::make('created_at')->label(__('Added at'))->state(fn (Customer $record): ?string => Show::dateTime($record->created_at)),
                TextEntry::make('notes')->label(__('Notes'))->placeholder('—')->columnSpan(2),
            ]),
            BalanceLines::customer(),
        ]);
    }
}
