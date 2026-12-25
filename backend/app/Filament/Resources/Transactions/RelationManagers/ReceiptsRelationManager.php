<?php

declare(strict_types=1);

namespace App\Filament\Resources\Transactions\RelationManagers;

use App\Domain\Finance\Receipt;
use App\Domain\Finance\ReceiptService;
use App\Filament\Support\RefreshesTogether;
use App\Filament\Support\Show;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ReceiptsRelationManager extends RelationManager
{
    use RefreshesTogether;

    protected static string $relationship = 'receipts';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Receipts');
    }

    public function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('Nothing here yet'))
            ->defaultSort('id')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('attachment'))
            ->columns([
                TextColumn::make('kind')->label(__('File'))->state(fn (Receipt $record): string => $record->attachment->kind === 'image' ? __('Photo') : __('PDF file')),
                TextColumn::make('linked_at')->label(__('Attached at'))->state(fn (Receipt $record): ?string => Show::dateTime($record->linked_at)),
            ])
            ->recordActions([
                // The link is made when the window opens, because it is only good for a few minutes.
                Action::make('open')->label(__('Show the receipt'))->modalHeading(__('Receipt'))
                    ->modalContent(fn (Receipt $record): View => view('filament.receipts.show', [
                        'url' => app(ReceiptService::class)->temporaryUrl($record->attachment),
                        'isImage' => $record->attachment->kind === 'image',
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(fn (): string => __('Back')),
            ]);
    }
}
