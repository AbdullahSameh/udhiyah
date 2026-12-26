<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Domain\Customers\Customer;
use App\Domain\Farms\Farm;
use App\Domain\Seasons\Season;
use App\Domain\Seasons\SeasonService;
use App\Domain\Seasons\SeasonStatus;
use App\Presentation\Show;
use App\Support\Digits;
use App\Support\Exceptions\InvalidValue;
use App\Support\Money;
use App\Support\ShareFraction;
use App\Support\Text;
use App\Support\WeightKg;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;

/** Form fields used by more than one screen. */
final class Fields
{
    /** An amount or weight as people type it. The domain value objects parse it, so "5,500" and Arabic digits both work. */
    public static function number(string $name, string $label): TextInput
    {
        return TextInput::make($name)->label($label)->inputMode('decimal')->maxLength(20);
    }

    public static function integer(string $name, string $label, int $min, int $max): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->inputMode('numeric')
            ->required()
            ->mutateStateForValidationUsing(fn (mixed $state): string => Digits::fromInput((string) $state))
            ->rules(['integer', "between:{$min},{$max}"])
            ->dehydrateStateUsing(fn (mixed $state): int => (int) Digits::fromInput((string) $state));
    }

    /** Any way of writing the number is accepted; the domain normalizes it. */
    public static function phone(string $name, string $label): TextInput
    {
        return TextInput::make($name)->label($label)->inputMode('tel')->maxLength(40);
    }

    public static function reason(bool|Closure $required = true): Textarea
    {
        return Textarea::make('reason')->label(__('Reason'))->rows(2)->maxLength(Text::MAX_NOTES)->required($required);
    }

    public static function notes(): Textarea
    {
        return Textarea::make('notes')->label(__('Notes'))->rows(2)->maxLength(Text::MAX_NOTES);
    }

    public static function share(): Select
    {
        return Select::make('share')->label(__('Share'))->required()->options(fn (): array => collect(ShareFraction::allValid())
            ->mapWithKeys(fn (ShareFraction $share) => [(string) $share => Show::share($share)])->all());
    }

    /** Open seasons only, starting with the current one. */
    public static function season(): Select
    {
        return Select::make('season_id')->label(__('Season'))->required()
            ->options(fn (): array => Season::query()->where('status', SeasonStatus::Open)->orderByDesc('year')->pluck('name', 'id')->all())
            ->default(self::openSeasonId(...));
    }

    /** For showing data: closed seasons too, starting with the current one. */
    public static function anySeason(): Select
    {
        return Select::make('season_id')->label(__('Season'))
            ->options(fn (): array => Season::query()->orderByDesc('year')->pluck('name', 'id')->all())
            ->default(self::currentSeasonId(...));
    }

    /** Found by name, number or reference. */
    public static function customer(string $name = 'customer_id'): Select
    {
        $label = fn (Customer $customer): string => Show::join($customer->name, $customer->primaryPhone?->local(), $customer->reference);

        return Select::make($name)->label(__('Customer'))->searchable()
            ->searchPrompt(fn (): string => __('Name, number or reference'))
            ->getSearchResultsUsing(fn (string $search): array => Customer::query()->matching($search)->with('primaryPhone')->orderBy('name')->limit(20)->get()
                ->mapWithKeys(fn (Customer $customer) => [$customer->id => $label($customer)])->all())
            ->getOptionLabelUsing(function (mixed $value) use ($label): ?string {
                $customer = Customer::query()->find($value);

                return $customer === null ? null : $label($customer);
            });
    }

    public static function farm(): Select
    {
        return Select::make('farm_id')->label(__('Farm'))->searchable()
            ->options(fn (): array => Farm::query()->orderBy('name')->pluck('name', 'id')->all());
    }

    /** For showing data: a closed season is still the one people look at. */
    public static function currentSeasonId(): ?int
    {
        return app(SeasonService::class)->current()?->id;
    }

    /** For entering data: nothing can be added to a closed season. */
    public static function openSeasonId(): ?int
    {
        $season = app(SeasonService::class)->current();

        return $season?->isOpen() === true ? $season->id : null;
    }

    /** What the record's version was when the window opened, so a change by someone else is noticed. */
    public static function version(): Hidden
    {
        return Hidden::make('version')->required();
    }

    /** An empty date field means there is none. */
    public static function toDate(mixed $input): ?CarbonImmutable
    {
        return blank($input) ? null : CarbonImmutable::parse((string) $input);
    }

    /** A value shown next to the fields. */
    public static function current(string $label, Closure $state): TextEntry
    {
        return TextEntry::make('current')->label($label)->state($state);
    }

    /**
     * What a value would change, before it is saved (D-06).
     *
     * @param  Closure  $lines  returns the lines, or null while there is nothing to preview; gets Filament's usual injected values
     */
    public static function impact(Closure $lines): TextEntry
    {
        // The label, the lines and the visibility all need the preview: work it out once per value.
        $known = [];
        $read = function (TextEntry $component) use ($lines, &$known): ?array {
            $key = serialize([$component->getRecord()?->getKey(), $component->getContainer()->getRawState()]);
            if (! array_key_exists($key, $known)) {
                $known[$key] = $component->evaluate($lines);
            }

            return $known[$key];
        };

        return TextEntry::make('impact')
            ->label(fn (TextEntry $component): string => __('What will change (:count)', ['count' => count($read($component) ?? [])]))
            ->state($read)
            ->placeholder(__('No amount changes.'))
            ->hidden(fn (TextEntry $component): bool => $read($component) === null)
            ->bulleted()
            ->limitList(10)
            ->expandableLimitedList();
    }

    /** Null while the text isn't a valid amount: the field shows the error when the form is sent. */
    public static function tryMoney(mixed $input, bool $zeroAllowed = false): ?Money
    {
        try {
            return $zeroAllowed ? Money::parseNonNegative((string) $input) : Money::parsePositive((string) $input);
        } catch (InvalidValue) {
            return null;
        }
    }

    public static function tryWeight(mixed $input): ?WeightKg
    {
        try {
            return WeightKg::parse((string) $input);
        } catch (InvalidValue) {
            return null;
        }
    }
}
