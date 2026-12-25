<?php

declare(strict_types=1);

namespace App\Filament\Resources\CowGroups;

use App\Domain\Groups\CowGroup;
use App\Filament\Resources\CowGroups\Pages\CreateCowGroup;
use App\Filament\Resources\CowGroups\Pages\ListCowGroups;
use App\Filament\Resources\CowGroups\Pages\ViewCowGroup;
use App\Filament\Resources\CowGroups\RelationManagers\AssignmentHistoryRelationManager;
use App\Filament\Resources\CowGroups\RelationManagers\MembersRelationManager;
use App\Filament\Resources\CowGroups\Schemas\CowGroupForm;
use App\Filament\Resources\CowGroups\Schemas\CowGroupInfolist;
use App\Filament\Resources\CowGroups\Tables\CowGroupsTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class CowGroupResource extends Resource
{
    protected static ?string $model = CowGroup::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static ?int $navigationSort = 3;

    public static function getModelLabel(): string
    {
        return __('cow group');
    }

    public static function getPluralModelLabel(): string
    {
        return __('cow groups');
    }

    public static function hasRecordTitle(): bool
    {
        return true;
    }

    public static function getRecordTitle(?Model $record): ?string
    {
        return $record instanceof CowGroup ? $record->reference : null;
    }

    public static function form(Schema $schema): Schema
    {
        return CowGroupForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return CowGroupInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CowGroupsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            MembersRelationManager::class,
            AssignmentHistoryRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCowGroups::route('/'),
            'create' => CreateCowGroup::route('/create'),
            'view' => ViewCowGroup::route('/{record}'),
        ];
    }
}
