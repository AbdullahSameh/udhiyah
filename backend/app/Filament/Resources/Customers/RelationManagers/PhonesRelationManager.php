<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Domain\Customers\CustomerPhone;
use App\Domain\Customers\CustomerService;
use App\Domain\Shared\ActorContext;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use App\Filament\Support\RefreshesTogether;
use App\Filament\Support\Show;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class PhonesRelationManager extends RelationManager
{
    use RefreshesTogether;

    protected static string $relationship = 'phones';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Mobile numbers');
    }

    public function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('Nothing here yet'))
            ->defaultSort('is_primary', 'desc')
            ->columns([
                TextColumn::make('number')->label(__('Mobile number'))->state(fn (CustomerPhone $record): string => $record->local()),
                TextColumn::make('primary')->label(__('Main number'))->state(fn (CustomerPhone $record): string => $record->is_primary ? __('Yes') : ''),
                TextColumn::make('created_at')->label(__('Added at'))->state(fn (CustomerPhone $record): ?string => Show::dateTime($record->created_at)),
            ])
            ->recordActions([
                DomainAction::make('setPrimary', fn (ActorContext $actor, array $data, CustomerPhone $record) => app(CustomerService::class)->setPrimary($actor, $record))
                    ->label(__('Make main number'))
                    ->requiresConfirmation()
                    ->visible(fn (CustomerPhone $record): bool => ! $record->is_primary),
                DomainAction::make('releasePhone', fn (ActorContext $actor, array $data, CustomerPhone $record) => app(CustomerService::class)->releasePhone($actor, $record, $data['reason']))
                    ->label(__('Remove number'))
                    ->color('danger')
                    ->modalDescription(__('Another customer can be registered with this number afterwards.'))
                    ->schema([Fields::reason()])
                    ->visible(fn (CustomerPhone $record): bool => $record->customer->phones()->count() > 1),
            ]);
    }
}
