<?php

declare(strict_types=1);

namespace App\Filament\Resources\CowGroups\RelationManagers;

use App\Domain\Groups\GroupCowAssignment;
use App\Filament\Support\RefreshesTogether;
use App\Filament\Support\Show;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AssignmentHistoryRelationManager extends RelationManager
{
    use RefreshesTogether;

    protected static string $relationship = 'assignments';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Cow history');
    }

    public function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('Nothing here yet'))
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('cow.farm'))
            ->columns([
                TextColumn::make('cow')->label(__('Cow'))->state(fn (GroupCowAssignment $record): string => $record->cow->reference),
                TextColumn::make('cow.farm.name')->label(__('Farm')),
                TextColumn::make('weight')->label(__('Weight'))->state(fn (GroupCowAssignment $record): string => Show::weight($record->cow->weight_kg)),
                TextColumn::make('started_at')->label(__('Assigned at'))->state(fn (GroupCowAssignment $record): ?string => Show::dateTime($record->started_at)),
                TextColumn::make('end')->label(__('Status'))->state(fn (GroupCowAssignment $record): string => match ($record->end_reason) {
                    null => __('With the group'),
                    'replaced' => __('Replaced'),
                    default => __('Taken away'),
                }),
                TextColumn::make('ended_at')->label(__('Left at'))->state(fn (GroupCowAssignment $record): ?string => Show::dateTime($record->ended_at))->placeholder('—'),
            ]);
    }
}
