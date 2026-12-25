<?php

declare(strict_types=1);

namespace App\Filament\Resources\CowGroups\Schemas;

use App\Domain\Groups\CowGroup;
use App\Domain\Groups\GroupAllocationService;
use App\Domain\Pricing\AllocationSplit;
use App\Domain\Pricing\ChargeCalculator;
use App\Filament\Support\Show;
use Closure;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class CowGroupInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Cow group'))->columns(3)->columnSpanFull()->components([
                TextEntry::make('reference')->label(__('Reference')),
                TextEntry::make('season.name')->label(__('Season')),
                TextEntry::make('status')->label(__('Status'))->badge()->color(fn (CowGroup $record): string => $record->isOpen() ? 'success' : 'gray')
                    ->state(fn (CowGroup $record): string => Show::groupStatus($record->status)),
                TextEntry::make('participants')->label(__('Participants'))
                    ->state(fn (CowGroup $record): string => Show::outOf(app(GroupAllocationService::class)->state($record)->participants, GroupAllocationService::MAX_PARTICIPANTS)),
                TextEntry::make('available')->label(__('Not booked yet'))
                    ->state(fn (CowGroup $record): string => Show::units(app(GroupAllocationService::class)->state($record)->availableUnits)),
                TextEntry::make('cow')->label(__('Cow'))->placeholder('—')->state(fn (CowGroup $record): ?string => $record->activeCow === null
                    ? null
                    : Show::join($record->activeCow->reference, Show::weight($record->activeCow->weight_kg))),
                TextEntry::make('notes')->label(__('Notes'))->placeholder('—')->columnSpanFull(),
            ]),
            self::split(__('Cow value'), 'cow', fn (CowGroup $record): ?AllocationSplit => app(ChargeCalculator::class)->groupSplit($record)->cow),
            self::split(__('Slaughtering fee'), 'fee', fn (CowGroup $record): ?AllocationSplit => app(ChargeCalculator::class)->groupSplit($record)->fee),
        ]);
    }

    /** @param Closure(CowGroup): ?AllocationSplit $splitOf null while something is missing */
    private static function split(string $heading, string $name, Closure $splitOf): Section
    {
        $entry = fn (string $part, string $label): TextEntry => TextEntry::make("{$name}_{$part}")->label($label)
            ->state(fn (CowGroup $record): string => Show::money($splitOf($record)?->{$part}));

        return Section::make($heading)->columns(4)->columnSpanFull()->components([
            $entry('total', __('Total')),
            $entry('charged', __('Charged to members')),
            $entry('open', __('Not booked yet')),
            $entry('rounding', __('Rounding difference')),
        ]);
    }
}
