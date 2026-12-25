<?php

declare(strict_types=1);

namespace App\Filament\Resources\FarmOrders\RelationManagers;

use App\Domain\Farms\FarmInstallment;
use App\Domain\Finance\BalanceService;
use App\Domain\Finance\InstallmentBalance;
use App\Filament\Resources\FarmOrders\Actions\FarmOrderActions;
use App\Filament\Support\RefreshesTogether;
use App\Filament\Support\Show;
use Filament\Actions\ActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class InstallmentsRelationManager extends RelationManager
{
    use RefreshesTogether;

    protected static string $relationship = 'installments';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Installments');
    }

    public function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('Nothing here yet'))
            ->defaultSort('seq')
            ->columns([
                TextColumn::make('seq')->label(__('Number')),
                TextColumn::make('due_on')->label(__('Due on'))->date('Y-m-d')->placeholder('—'),
                TextColumn::make('amount')->label(__('Planned amount'))->state(fn (FarmInstallment $record): string => Show::money($record->planned_amount)),
                TextColumn::make('paid')->label(__('Paid'))->state(fn (FarmInstallment $record): string => Show::money(self::balance($record)->paid)),
                TextColumn::make('remaining')->label(__('Remaining'))->state(fn (FarmInstallment $record): string => Show::money(self::balance($record)->remaining())),
                TextColumn::make('notes')->label(__('Notes'))->placeholder('—')->wrap(),
            ])
            ->modifyQueryUsing(fn (Builder $query) => $query->with('order.season'))
            ->recordActions([ActionGroup::make(FarmOrderActions::ofInstallment())]);
    }

    private static function balance(FarmInstallment $installment): InstallmentBalance
    {
        return app(BalanceService::class)->installments(collect([$installment]))[0];
    }
}
