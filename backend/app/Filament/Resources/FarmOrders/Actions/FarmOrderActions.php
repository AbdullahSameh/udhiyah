<?php

declare(strict_types=1);

namespace App\Filament\Resources\FarmOrders\Actions;

use App\Domain\Farms\FarmOrder;
use App\Domain\Farms\FarmService;
use App\Domain\Shared\ActorContext;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use App\Support\Money;
use App\Support\WeightKg;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;

class FarmOrderActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        $isOpen = fn (FarmOrder $record): bool => $record->season->isOpen();

        return [
            DomainAction::make('registerCow', fn (ActorContext $actor, array $data, FarmOrder $record) => app(FarmService::class)->registerCow(
                $actor, $record, $data['tag'] ?? null, filled($data['weight'] ?? null) ? WeightKg::parse((string) $data['weight']) : null,
            ), ['duplicate_cow_tag' => 'tag', 'invalid_weight' => 'weight'])
                ->label(__('Register a cow'))
                ->schema([
                    TextInput::make('tag')->label(__('Tag number'))->maxLength(FarmService::MAX_TAG),
                    Fields::number('weight', __('Weight in kg'))->helperText(__('You can leave it empty and record it later.')),
                ])
                ->visible($isOpen),
            DomainAction::make('amendCount', fn (ActorContext $actor, array $data, FarmOrder $record) => app(FarmService::class)->amendCount(
                $actor, $record, $data['new_count'], $data['reason'],
            ), ['count_below_registered' => 'new_count', 'invalid_count' => 'new_count'])
                ->label(__('Change the agreed number'))
                ->color('gray')
                ->schema([
                    Fields::current(__('Agreed cows'), fn (FarmOrder $record): int => $record->agreed_count),
                    Fields::integer('new_count', __('New number of cows'), 0, FarmService::MAX_AGREED_COUNT)
                        ->helperText(__('Enter 0 if the order was called off')),
                    Fields::reason(),
                ])
                ->visible($isOpen),
            DomainAction::make('addInstallment', fn (ActorContext $actor, array $data, FarmOrder $record) => app(FarmService::class)->addInstallment(
                $actor,
                $record,
                filled($data['due_on'] ?? null) ? CarbonImmutable::parse($data['due_on']) : null,
                filled($data['planned_amount'] ?? null) ? Money::parsePositive((string) $data['planned_amount']) : null,
                $data['notes'] ?? null,
            ), ['invalid_money' => 'planned_amount'])
                ->label(__('Plan an installment'))
                ->color('gray')
                ->modalDescription(__('This is a reminder of what to pay the farm. It does not record a payment.'))
                ->schema([
                    DatePicker::make('due_on')->label(__('Due on')),
                    Fields::number('planned_amount', __('Planned amount')),
                    Fields::notes(),
                ])
                ->visible($isOpen),
        ];
    }
}
