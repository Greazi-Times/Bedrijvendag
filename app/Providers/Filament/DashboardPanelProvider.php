<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\RequestPasswordReset;
use App\Filament\Pages\Auth\TwoFactorChallenge;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\SecurityOverview;
use App\Filament\Widgets\BorrelEnrollmentsPerEventChart;
use App\Filament\Widgets\CompaniesPerEventChart;
use App\Filament\Widgets\DashboardStatsOverview;
use App\Http\Middleware\EnforceAuthSecurity;
use Filafly\Icons\Phosphor\PhosphorIcons;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Jeffgreco13\FilamentBreezy\BreezyCore;

class DashboardPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('dashboard')
            ->path('dashboard')
            ->viteTheme('resources/css/filament/dashboard/theme.css')
            ->brandName('ATIx Bedrijvendag')
            ->brandLogo(asset('favicon.svg'))
            ->brandLogoHeight('2rem')
            ->favicon(asset('favicon.svg'))
            ->defaultThemeMode(ThemeMode::Light)
            ->font('Geist')
            ->sidebarCollapsibleOnDesktop()
            ->renderHook(
                PanelsRenderHook::HEAD_START,
                fn (): string => view('filament.theme-cookie-sync')->render(),
            )
            ->login(Login::class)
            ->passwordReset(RequestPasswordReset::class)
            ->colors([
                'primary' => '#ff6600',
                'info' => '#3b82f6',
                'gray' => Color::Slate,
                'success' => Color::Emerald,
                'warning' => Color::Amber,
                'danger' => Color::Rose,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            // Daily work first, configuration last.
            ->navigationGroups([
                'Edition',
                'Company',
                'Catalog',
                'Settings',
                'Administration',
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->livewireComponents(SecurityOverview::widgetComponents())
            ->widgets([
                AccountWidget::class,
                DashboardStatsOverview::class,
                BorrelEnrollmentsPerEventChart::class,
                CompaniesPerEventChart::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                EnforceAuthSecurity::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            // Unknown dashboard URLs and methods pass the same auth middleware as real pages,
            // so a 404 here is indistinguishable from a page the visitor may not open.
            ->authenticatedRoutes(fn () => Route::any('{path?}', fn () => abort(404))
                ->where('path', '.*')
                ->name('missing')
                ->fallback())
            // ->authGuard('customers')
            ->plugins([
                PhosphorIcons::make(),
                BreezyCore::make()
                    ->myProfile(
                        shouldRegisterNavigation: true, // Customizes the 'account' link label in the panel User Menu (default = null)
                        userMenuLabel: 'My Profile', // Sets the navigation group for the My Profile page (default = null)
                    )->enableTwoFactorAuthentication(
                        force: true, // force the user to enable 2FA before they can use the application (default = false)
                        action: TwoFactorChallenge::class,
                    ),
            ]);
    }
}
