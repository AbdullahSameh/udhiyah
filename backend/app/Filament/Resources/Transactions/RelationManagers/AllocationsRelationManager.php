<?php

declare(strict_types=1);

namespace App\Filament\Resources\Transactions\RelationManagers;

use App\Domain\Farms\FarmInstallment;
use App\Domain\Finance\PaymentAllocation;
use App\Domain\Reservations\Reservation;
use App\Filament\Resources\FarmOrders\FarmOrderResource;
use App\Filament\Resources\Reservations\ReservationResource;
use App\Filament\Resources\Transactions\Actions\TransactionActions;
use App\Filament\Support\RefreshesTogether;
use App\Filament\Support\Show;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AllocationsRelationManager extends RelationManager
{
    use RefreshesTogether;

    protected static string $relationship = 'allocations';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('What it pays for');
    }

    public function table(Table $table): Table
    {
        return $table
            ->emptyStateHeading(__('Nothing here yet'))
            ->defaultSort('id')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['reservation.customer', 'farmOrder.farm', 'installment.order.farm', 'transaction.season', 'transaction.reversedBy']))
            ->columns([
                TextColumn::make('target')->label(__('Reservation or order'))->state(self::target(...))->url(self::url(...))->color('primary'),
                TextColumn::make('amount')->label(__('Amount'))->state(fn (PaymentAllocation $record): string => Show::money($record->amount)),
                TextColumn::make('status')->label(__('Status'))->badge()->color(fn (PaymentAllocation $record): string => $record->isActive() ? 'success' : 'gray')
                    ->state(fn (PaymentAllocation $record): string => Show::allocationStatus($record->status)),
                TextColumn::make('void_reason')->label(__('Taken off because'))->placeholder('—')->wrap(),
            ])
            ->recordActions([TransactionActions::voidAllocation()]);
    }

    private static function target(PaymentAllocation $record): string
    {
        $target = $record->target();

        return match (true) {
            $target instanceof Reservation => Show::join($target->reference, $target->customer->name, $target->beneficiary_name),
            $target instanceof FarmInstallment => Show::join($target->order->reference, __('Installment :number', ['number' => $target->seq])),
            default => Show::join($target->reference, $target->farm->name),
        };
    }

    private static function url(PaymentAllocation $record): string
    {
        $target = $record->target();

        return match (true) {
            $target instanceof Reservation => ReservationResource::getUrl('view', ['record' => $target]),
            $target instanceof FarmInstallment => FarmOrderResource::getUrl('view', ['record' => $target->order]),
            default => FarmOrderResource::getUrl('view', ['record' => $target]),
        };
    }
}
