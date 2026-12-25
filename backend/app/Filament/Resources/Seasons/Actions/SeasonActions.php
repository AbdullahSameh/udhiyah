<?php

declare(strict_types=1);

namespace App\Filament\Resources\Seasons\Actions;

use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonPriceField;
use App\Domain\Seasons\SeasonService;
use App\Domain\Shared\ActorContext;
use App\Filament\Resources\Seasons\Schemas\SeasonForm;
use App\Filament\Support\DomainAction;
use App\Filament\Support\Fields;
use App\Filament\Support\ImpactLines;
use App\Filament\Support\Show;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Utilities\Get;

/** The selling price and the slaughtering fee are two separate values, each with its own button (D-14). */
class SeasonActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        return [
            self::set('setSellingPrice', __('Set selling price'), 'price', SeasonPriceField::SellingPrice),
            self::set('setSlaughterFee', __('Set slaughtering fee'), 'fee', SeasonPriceField::SlaughterFee),
            self::clear('clearSellingPrice', __('Clear selling price'), SeasonPriceField::SellingPrice),
            self::clear('clearSlaughterFee', __('Clear slaughtering fee'), SeasonPriceField::SlaughterFee),
            DomainAction::make('setCurrent', fn (ActorContext $actor, array $data, Season $record) => app(SeasonService::class)->setCurrent($actor, $record))
                ->label(__('Make current season'))
                ->color('gray')
                ->requiresConfirmation()
                ->visible(fn (Season $record): bool => $record->isOpen() && ! $record->is_current),
            DomainAction::make('closeSeason', fn (ActorContext $actor, array $data, Season $record) => app(SeasonService::class)->close($actor, $record, $data['reason']))
                ->label(__('Close season'))
                ->color('danger')
                ->modalDescription(__('Nothing in this season can be changed until someone reopens it.'))
                ->schema([
                    TextEntry::make('review')->label(__('Not complete yet'))
                        ->state(fn (Season $record): array => ImpactLines::review(app(SeasonService::class)->review($record)))
                        ->placeholder(__('Nothing is open.'))
                        ->bulleted(),
                    Fields::reason(),
                ])
                ->visible(fn (Season $record): bool => $record->isOpen()),
            DomainAction::make('reopenSeason', fn (ActorContext $actor, array $data, Season $record) => app(SeasonService::class)->reopen($actor, $record, $data['reason']))
                ->label(__('Reopen season'))
                ->schema([Fields::reason()])
                ->visible(fn (Season $record): bool => ! $record->isOpen()),
            DomainAction::make('editDetails', fn (ActorContext $actor, array $data, Season $record) => app(SeasonService::class)->updateDetails(
                $actor, $record, $data['name'], Fields::toDate($data['starts_on'] ?? null), Fields::toDate($data['ends_on'] ?? null), (int) $data['version'],
            ))
                ->label(__('Edit details'))->color('gray')
                ->fillForm(fn (Season $record): array => [
                    'version' => $record->version,
                    'name' => $record->name,
                    'starts_on' => $record->starts_on?->toDateString(),
                    'ends_on' => $record->ends_on?->toDateString(),
                ])
                ->schema([Fields::version(), SeasonForm::name(), ...SeasonForm::dates()])
                ->visible(fn (Season $record): bool => $record->isOpen()),
        ];
    }

    private static function set(string $name, string $label, string $input, SeasonPriceField $field): Action
    {
        $isFee = $field === SeasonPriceField::SlaughterFee;

        return DomainAction::make($name, function (ActorContext $actor, array $data, Season $record) use ($field, $input, $isFee): void {
            $value = $isFee ? Money::parseNonNegative((string) $data[$input]) : Money::parsePositive((string) $data[$input]);
            self::save($actor, $record, $field, $value, $data);
        }, ['invalid_money' => $input])
            ->label($label)
            ->fillForm(fn (Season $record): array => ['version' => $record->version])
            ->schema([
                Fields::version(),
                Fields::current(__('Current value'), fn (Season $record): string => Show::seasonPrice($field, $record->price($field))),
                Fields::number($input, $isFee ? __('New fee per cow') : __('New price per kg'))
                    ->required()
                    ->live(debounce: 500)
                    ->helperText($isFee ? __('Enter 0 if slaughtering is free') : null),
                Fields::impact(function (Get $get, Season $record) use ($field, $input, $isFee): ?array {
                    $value = Fields::tryMoney($get($input), zeroAllowed: $isFee);

                    return $value === null ? null : self::impact($record, $field, $value);
                }),
                Fields::reason(fn (Season $record): bool => $record->price($field) !== null),
            ])
            ->visible(fn (Season $record): bool => $record->isOpen());
    }

    private static function clear(string $name, string $label, SeasonPriceField $field): Action
    {
        return DomainAction::make($name, fn (ActorContext $actor, array $data, Season $record) => self::save($actor, $record, $field, null, $data))
            ->label($label)
            ->color('gray')
            ->fillForm(fn (Season $record): array => ['version' => $record->version])
            ->schema([
                Fields::version(),
                Fields::current(__('Current value'), fn (Season $record): string => Show::seasonPrice($field, $record->price($field))),
                Fields::impact(fn (Season $record): array => self::impact($record, $field, null)),
                Fields::reason(),
            ])
            ->visible(fn (Season $record): bool => $record->isOpen() && $record->price($field) !== null);
    }

    /** @param array<string, mixed> $data */
    private static function save(ActorContext $actor, Season $season, SeasonPriceField $field, ?Money $value, array $data): void
    {
        $service = app(SeasonService::class);
        $arguments = [$actor, $season, $value, $data['reason'] ?? null, (int) $data['version']];

        $field === SeasonPriceField::SlaughterFee ? $service->setSlaughterFee(...$arguments) : $service->setSellingPrice(...$arguments);
    }

    /** @return list<string> */
    private static function impact(Season $season, SeasonPriceField $field, ?Money $value): array
    {
        $service = app(SeasonService::class);

        return ImpactLines::season($field === SeasonPriceField::SlaughterFee
            ? $service->previewSlaughterFeeChange($season, $value)
            : $service->previewSellingPriceChange($season, $value));
    }
}
