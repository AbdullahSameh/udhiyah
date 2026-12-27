<?php

declare(strict_types=1);

namespace App\Filament\Resources\OperationDrafts\RelationManagers;

use App\Domain\Finance\Attachment;
use App\Domain\Finance\ReceiptService;
use App\Filament\Support\RefreshesTogether;
use App\Presentation\Show;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;

class AttachmentsRelationManager extends RelationManager
{
    use RefreshesTogether;

    protected static string $relationship = 'attachments';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Receipts');
    }

    public function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('Nothing here yet'))
            ->defaultSort('attachments.id')
            ->columns([
                TextColumn::make('kind')->label(__('File'))->state(fn (Attachment $record): string => $record->kind === 'image' ? __('Photo') : __('PDF file'))
                    ->description(fn (Attachment $record): ?string => $record->purged_at === null ? null : __('The photo was deleted, because its operation was cancelled long ago.')),
                TextColumn::make('created_at')->label(__('Received at'))->state(fn (Attachment $record): ?string => Show::dateTime($record->created_at)),
            ])
            ->recordActions([
                // The link is made when the window opens, because it is only good for a few minutes.
                Action::make('open')->label(__('Show the receipt'))->modalHeading(__('Receipt'))
                    ->visible(fn (Attachment $record): bool => $record->purged_at === null)
                    ->modalContent(fn (Attachment $record): View => view('filament.receipts.show', [
                        'url' => app(ReceiptService::class)->temporaryUrl($record),
                        'isImage' => $record->kind === 'image',
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(fn (): string => __('Back')),
            ]);
    }
}
