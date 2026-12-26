<?php

declare(strict_types=1);

namespace App\Filament\Resources\OperationDrafts\Tables;

use App\Domain\Drafts\DraftState;
use App\Domain\Drafts\DraftType;
use App\Domain\Drafts\OperationDraft;
use App\Presentation\DraftText;
use App\Presentation\Show;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OperationDraftsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['createdBy', 'season'])
                ->orderByRaw('state IN (?, ?) DESC', array_column(DraftState::open(), 'value'))->orderByDesc('id'))
            ->emptyStateHeading(__('Nothing here yet'))
            ->columns([
                TextColumn::make('reference')->label(__('Reference'))->state(fn (OperationDraft $record): string => $record->reference),
                TextColumn::make('type')->label(__('Kind of operation'))->state(fn (OperationDraft $record): string => DraftText::type($record->type)),
                TextColumn::make('about')->label(__('About'))->state(fn (OperationDraft $record): ?string => DraftText::about($record))->placeholder('—'),
                TextColumn::make('state')->label(__('Status'))->badge()->state(fn (OperationDraft $record): string => DraftText::state($record->state))->color(fn (OperationDraft $record): string => self::color($record)),
                TextColumn::make('season.name')->label(__('Season'))->placeholder('—'),
                TextColumn::make('createdBy.name')->label(__('Started by')),
                TextColumn::make('created_at')->label(__('Started at'))->state(fn (OperationDraft $record): ?string => Show::dateTime($record->created_at)),
            ])
            ->filters([
                SelectFilter::make('state')->label(__('Status'))->options(fn (): array => collect(DraftState::cases())->mapWithKeys(fn (DraftState $s) => [$s->value => DraftText::state($s)])->all()),
                SelectFilter::make('type')->label(__('Kind of operation'))->options(fn (): array => collect(DraftType::cases())->mapWithKeys(fn (DraftType $t) => [$t->value => DraftText::type($t)])->all()),
            ]);
    }

    public static function color(OperationDraft $draft): string
    {
        return match ($draft->state) {
            DraftState::Pending => 'warning',
            DraftState::NeedsReview => 'info',
            DraftState::Posted => 'success',
            DraftState::Cancelled => 'gray',
        };
    }
}
