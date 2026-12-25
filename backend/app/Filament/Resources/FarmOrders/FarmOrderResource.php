<?php

declare(strict_types=1);

namespace App\Filament\Resources\FarmOrders;

use App\Domain\Farms\FarmOrder;
use App\Filament\Resources\FarmOrders\Pages\CreateFarmOrder;
use App\Filament\Resources\FarmOrders\Pages\ListFarmOrders;
use App\Filament\Resources\FarmOrders\Pages\ViewFarmOrder;
use App\Filament\Resources\FarmOrders\RelationManagers\CowsRelationManager;
use App\Filament\Resources\FarmOrders\RelationManagers\InstallmentsRelationManager;
use App\Filament\Resources\FarmOrders\Schemas\FarmOrderForm;
use App\Filament\Resources\FarmOrders\Schemas\FarmOrderInfolist;
use App\Filament\Resources\FarmOrders\Tables\FarmOrdersTable;
use App\Filament\Support\Show;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class FarmOrderResource extends Resource
{
    protected static ?string $model = FarmOrder::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 4;

    public static function getModelLabel(): string
    {
        return __('farm order');
    }

    public static function getPluralModelLabel(): string
    {
        return __('farm orders');
    }

    public static function hasRecordTitle(): bool
    {
        return true;
    }

    public static function getRecordTitle(?Model $record): ?string
    {
        return $record instanceof FarmOrder ? Show::join($record->reference, $record->farm->name) : null;
    }

    public static function form(Schema $schema): Schema
    {
        return FarmOrderForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return FarmOrderInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return FarmOrdersTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            CowsRelationManager::class,
            InstallmentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFarmOrders::route('/'),
            'create' => CreateFarmOrder::route('/create'),
            'view' => ViewFarmOrder::route('/{record}'),
        ];
    }
}
