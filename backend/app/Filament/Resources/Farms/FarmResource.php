<?php

declare(strict_types=1);

namespace App\Filament\Resources\Farms;

use App\Domain\Farms\Farm;
use App\Filament\Resources\Farms\Pages\CreateFarm;
use App\Filament\Resources\Farms\Pages\ListFarms;
use App\Filament\Resources\Farms\Pages\ViewFarm;
use App\Filament\Resources\Farms\RelationManagers\PriceHistoryRelationManager;
use App\Filament\Resources\Farms\RelationManagers\SeasonPricesRelationManager;
use App\Filament\Resources\Farms\Schemas\FarmForm;
use App\Filament\Resources\Farms\Schemas\FarmInfolist;
use App\Filament\Resources\Farms\Tables\FarmsTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class FarmResource extends Resource
{
    protected static ?string $model = Farm::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHomeModern;

    protected static ?int $navigationSort = 5;

    public static function getModelLabel(): string
    {
        return __('farm');
    }

    public static function getPluralModelLabel(): string
    {
        return __('farms');
    }

    public static function hasRecordTitle(): bool
    {
        return true;
    }

    public static function getRecordTitle(?Model $record): ?string
    {
        return $record instanceof Farm ? $record->name : null;
    }

    public static function form(Schema $schema): Schema
    {
        return FarmForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return FarmInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return FarmsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            SeasonPricesRelationManager::class,
            PriceHistoryRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFarms::route('/'),
            'create' => CreateFarm::route('/create'),
            'view' => ViewFarm::route('/{record}'),
        ];
    }
}
