<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Support\NavigationGroup;
use App\Monitoring\HealthChecks;
use App\Monitoring\SystemAlert;
use App\Presentation\AlertText;
use App\Presentation\Show;
use BackedEnum;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/** What works right now and what went wrong. It only reads. */
class SystemStatusPage extends Page
{
    private const int SHOWN = 20;

    protected static ?string $slug = 'system-status';

    protected static ?int $navigationSort = 40;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    public static function getNavigationGroup(): NavigationGroup
    {
        return NavigationGroup::Settings;
    }

    public static function getNavigationLabel(): string
    {
        return __('System status');
    }

    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    public function content(Schema $schema): Schema
    {
        $checks = app(HealthChecks::class)->run()->checks;

        return $schema->components([
            Section::make(__('Right now'))->columns(3)->components([
                ...array_map(fn (string $name) => TextEntry::make($name)->label(Show::healthCheck($name))->badge()
                    ->color(match ($checks[$name]) {
                        'ok' => 'success',
                        'unknown' => 'gray',
                        default => 'danger',
                    })->state(Show::health($checks[$name])), array_keys($checks)),
                TextEntry::make('release')->label(__('Version'))->placeholder(__('Development'))->state(fn (): ?string => config('app.release')),
            ]),
            Section::make(__('Open problems'))->components([
                TextEntry::make('open')->hiddenLabel()->listWithLineBreaks()->placeholder(__('No problems'))
                    ->state(fn (): array => SystemAlert::query()->whereNull('closed_at')->orderByDesc('id')->get()
                        ->map(fn (SystemAlert $alert) => AlertText::problem($alert->kind, $alert->count).' '.AlertText::since($alert->opened_at))->all()),
            ]),
            Section::make(__('Problems that are over'))->components([
                TextEntry::make('closed')->hiddenLabel()->listWithLineBreaks()->placeholder(__('None'))
                    ->state(fn (): array => SystemAlert::query()->whereNotNull('closed_at')->orderByDesc('id')->limit(self::SHOWN)->get()
                        ->map(fn (SystemAlert $alert) => Show::join(AlertText::title($alert->kind), Show::dateTime($alert->opened_at), __('Over at :time', ['time' => Show::dateTime($alert->closed_at)])))->all()),
            ]),
        ]);
    }
}
