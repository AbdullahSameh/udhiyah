<?php

declare(strict_types=1);

namespace App\Filament\Resources\FarmOrders\Actions;

use App\Domain\Farms\Cow;
use App\Domain\Farms\FarmService;
use App\Domain\Shared\ActorContext;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use App\Filament\Support\ImpactLines;
use App\Filament\Support\Show;
use App\Support\WeightKg;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;

class CowActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        $canChange = fn (Cow $record): bool => ! $record->isRemoved() && $record->season->isOpen();
        $version = fn (Cow $record): array => ['version' => $record->version];

        return [
            DomainAction::make('recordWeight', fn (ActorContext $actor, array $data, Cow $record) => app(FarmService::class)->recordWeight(
                $actor, $record, WeightKg::parse((string) $data['weight']), $data['reason'] ?? null, (int) $data['version'],
            ), ['invalid_weight' => 'weight'])
                ->label(__('Record weight'))
                ->fillForm($version)
                ->schema([
                    Fields::version(),
                    Fields::current(__('Current value'), fn (Cow $record): string => Show::weight($record->weight_kg)),
                    Fields::number('weight', __('Weight in kg'))->required()->live(debounce: 500),
                    Fields::impact(function (Get $get, Cow $record): ?array {
                        $weight = Fields::tryWeight($get('weight'));

                        return $weight === null ? null : self::impact($record, $weight);
                    }),
                    Fields::reason(fn (Cow $record): bool => $record->weight_kg !== null),
                ])
                ->visible($canChange),
            DomainAction::make('clearWeight', fn (ActorContext $actor, array $data, Cow $record) => app(FarmService::class)->recordWeight(
                $actor, $record, null, $data['reason'], (int) $data['version'],
            ))
                ->label(__('Clear weight'))
                ->fillForm($version)
                ->schema([
                    Fields::version(),
                    Fields::current(__('Current value'), fn (Cow $record): string => Show::weight($record->weight_kg)),
                    Fields::impact(fn (Cow $record): array => self::impact($record, null)),
                    Fields::reason(),
                ])
                ->visible(fn (Cow $record): bool => $canChange($record) && $record->weight_kg !== null),
            DomainAction::make('setTag', fn (ActorContext $actor, array $data, Cow $record) => app(FarmService::class)->setCowTag(
                $actor, $record, $data['tag'] ?? null, $data['reason'] ?? null, (int) $data['version'],
            ), ['duplicate_cow_tag' => 'tag'])
                ->label(__('Set tag number'))
                ->fillForm(fn (Cow $record): array => ['version' => $record->version, 'tag' => $record->tag])
                ->schema([
                    Fields::version(),
                    TextInput::make('tag')->label(__('Tag number'))->maxLength(FarmService::MAX_TAG),
                    Fields::reason(fn (Cow $record): bool => $record->tag !== null),
                ])
                ->visible($canChange),
            DomainAction::make('removeCow', fn (ActorContext $actor, array $data, Cow $record) => app(FarmService::class)->removeCow($actor, $record, $data['reason']))
                ->label(__('Remove cow'))
                ->color('danger')
                ->modalDescription(__('The farm is not paid for a removed cow, and it cannot be restored.'))
                ->schema([Fields::reason()])
                ->visible($canChange),
        ];
    }

    /** @return list<string> */
    private static function impact(Cow $cow, ?WeightKg $weight): array
    {
        return ImpactLines::weight(app(FarmService::class)->previewWeightChange($cow, $weight));
    }
}
