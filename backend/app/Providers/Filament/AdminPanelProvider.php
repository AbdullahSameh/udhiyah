<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\InitialAvatarProvider;
use App\Filament\Support\NavigationGroup;
use App\Http\Middleware\SetLocale;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->defaultAvatarProvider(InitialAvatarProvider::class)
            ->colors([
                'primary' => Color::Amber,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            // Names only: given the enum itself, Filament translates the headings before the user's language is known.
            ->navigationGroups(array_column(NavigationGroup::cases(), 'name'))
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->middleware([SetLocale::class], isPersistent: true)
            ->userMenuItems([$this->languageSwitch()])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }

    /** One item named after the other language, in that language. */
    private function languageSwitch(): Action
    {
        $other = fn (): string => app()->getLocale() === 'ar' ? 'en' : 'ar';

        return Action::make('language')
            ->label(fn (): string => config('app.locales')[$other()])
            ->icon(Heroicon::OutlinedLanguage)
            ->url(fn (): string => route('locale', ['locale' => $other()]))
            ->postToUrl();
    }
}
