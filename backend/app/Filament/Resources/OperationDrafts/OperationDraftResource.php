<?php

declare(strict_types=1);

namespace App\Filament\Resources\OperationDrafts;

use App\Domain\Drafts\OperationDraft;
use App\Filament\Resources\OperationDrafts\Pages\ListOperationDrafts;
use App\Filament\Resources\OperationDrafts\Pages\ViewOperationDraft;
use App\Filament\Resources\OperationDrafts\RelationManagers\AttachmentsRelationManager;
use App\Filament\Resources\OperationDrafts\Schemas\DraftInfolist;
use App\Filament\Resources\OperationDrafts\Tables\OperationDraftsTable;
use App\Presentation\DraftText;
use App\Presentation\Show;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** The inbox: whatever was started and not saved yet. */
class OperationDraftResource extends Resource
{
    protected static ?string $model = OperationDraft::class;

    protected static ?string $slug = 'operation-drafts';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInbox;

    protected static ?int $navigationSort = 0;

    public static function getModelLabel(): string
    {
        return __('unfinished operation');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Unfinished operations');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = OperationDraft::query()->unfinished()->count();

        return $count === 0 ? null : (string) $count;
    }

    public static function hasRecordTitle(): bool
    {
        return true;
    }

    public static function getRecordTitle(?Model $record): ?string
    {
        return $record instanceof OperationDraft ? Show::join($record->reference, DraftText::type($record->type)) : null;
    }

    public static function infolist(Schema $schema): Schema
    {
        return DraftInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return OperationDraftsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [AttachmentsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOperationDrafts::route('/'),
            'view' => ViewOperationDraft::route('/{record}'),
        ];
    }
}
