<?php

declare(strict_types=1);

namespace App\Filament\Resources\Farms\Actions;

use App\Domain\Farms\Farm;
use App\Domain\Farms\FarmSeasonPrice;
use App\Domain\Farms\FarmService;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonStatus;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\Farms\Schemas\FarmForm;
use App\Filament\Resources\Transactions\Actions\TransactionActions;
use App\Filament\Resources\Transactions\Schemas\TransactionForm;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use App\Filament\Support\ImpactLines;
use App\Filament\Support\Show;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;

/** A farm has one price per season, for all its orders (D-17). */
class FarmActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        return [
            TransactionActions::farmPayment()->fillForm(fn (Farm $record): array => TransactionForm::filled(['farm_id' => $record->id])),
            self::setSeasonPrice(),
            self::clearSeasonPrice(),
            DomainAction::make('editDetails', fn (ActorContext $actor, array $data, Farm $record) => app(FarmService::class)
                ->updateFarm($actor, $record, $data['name'], $data['location'] ?? null, $data['notes'] ?? null))
                ->label(__('Edit details'))->color('gray')
                ->fillForm(fn (Farm $record): array => ['name' => $record->name, 'location' => $record->location, 'notes' => $record->notes])
                ->schema(FarmForm::details()),
            DomainAction::make('editOwner', fn (ActorContext $actor, array $data, Farm $record) => app(FarmService::class)
                ->updateOwner($actor, $record->owner, $data['name'], $data['phone'] ?? null, $data['notes'] ?? null))
                ->label(__('Edit the owner'))->color('gray')
                ->modalDescription(__('An owner can have several farms. The change shows on all of them.'))
                ->fillForm(fn (Farm $record): array => ['name' => $record->owner->name, 'phone' => $record->owner->phone, 'notes' => $record->owner->notes])
                ->schema(FarmForm::owner()),
        ];
    }

    private static function setSeasonPrice(): Action
    {
        return DomainAction::make('setSeasonPrice', fn (ActorContext $actor, array $data, Farm $record) => self::save($actor, $record, Money::parsePositive((string) $data['price']), $data), ['invalid_money' => 'price'])
            ->label(__('Set season price'))
            ->fillForm(fn (Farm $record): array => self::initial($record, Fields::openSeasonId()))
            ->schema([
                self::season(),
                Fields::version(),
                self::current(),
                Fields::number('price', __('New price per kg'))->required()->live(debounce: 500),
                Fields::impact(function (Get $get, Farm $record): ?array {
                    $price = Fields::tryMoney($get('price'));

                    return $price === null ? null : self::impact($record, $get('season_id'), $price);
                }),
                Fields::reason(fn (Get $get, Farm $record): bool => self::price($record, $get('season_id')) !== null),
            ]);
    }

    private static function clearSeasonPrice(): Action
    {
        $withPrice = fn (Farm $farm): Builder => Season::query()->where('status', SeasonStatus::Open)
            ->whereHas('farmPrices', fn (Builder $query) => $query->where('farm_id', $farm->id)->whereNotNull('purchase_price_per_kg'))
            ->orderByDesc('year');

        return DomainAction::make('clearSeasonPrice', fn (ActorContext $actor, array $data, Farm $record) => self::save($actor, $record, null, $data))
            ->label(__('Clear season price'))
            ->color('gray')
            ->fillForm(fn (Farm $record): array => self::initial($record, $withPrice($record)->value('id')))
            ->schema([
                self::season()->options(fn (Farm $record): array => $withPrice($record)->pluck('name', 'id')->all()),
                Fields::version(),
                self::current(),
                Fields::impact(fn (Get $get, Farm $record): ?array => self::impact($record, $get('season_id'), null)),
                Fields::reason(),
            ])
            ->visible(fn (Farm $record): bool => $withPrice($record)->exists());
    }

    /** The version belongs to the farm's price in the chosen season, so it changes with the season. */
    private static function season(): Select
    {
        return Fields::season()->live()
            ->afterStateUpdated(fn (Set $set, mixed $state, Farm $record) => $set('version', self::initial($record, (int) $state)['version']));
    }

    private static function current(): TextEntry
    {
        return Fields::current(__('Current value'), fn (Get $get, Farm $record): string => Show::money(self::price($record, $get('season_id'))));
    }

    /** @return array{season_id: ?int, version: ?int} */
    private static function initial(Farm $farm, ?int $seasonId): array
    {
        return ['season_id' => $seasonId, 'version' => $seasonId === null ? null : FarmSeasonPrice::forFarm($seasonId, $farm->id)->version];
    }

    private static function price(Farm $farm, mixed $seasonId): ?Money
    {
        return filled($seasonId) ? FarmSeasonPrice::forFarm((int) $seasonId, $farm->id)->purchase_price_per_kg : null;
    }

    /** @param array<string, mixed> $data */
    private static function save(ActorContext $actor, Farm $farm, ?Money $price, array $data): FarmSeasonPrice
    {
        $season = Season::query()->findOrFail($data['season_id']);

        return app(FarmService::class)->setSeasonPurchasePrice($actor, $season, $farm, $price, $data['reason'] ?? null, (int) $data['version']);
    }

    /** @return list<string>|null */
    private static function impact(Farm $farm, mixed $seasonId, ?Money $price): ?array
    {
        $season = Season::query()->find($seasonId);

        return $season === null ? null : ImpactLines::farm(app(FarmService::class)->previewSeasonPurchasePriceChange($season, $farm, $price));
    }
}
