<?php

namespace App\Providers\Filament;

use App\Filament\Gerant\Pages\Journee;
use App\Http\Middleware\ApplyTenantContext;
use App\Models\Tenant;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Espace du gérant de dépôt, pensé pour le smartphone : saisir les ventes et les dépenses
 * au moment où elles ont lieu, et voir sa journée. Rien d'autre (ni prix d'achat, ni
 * bénéfices, ni paramètres).
 */
class GerantPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('gerant')
            ->path('gerant')
            ->login()
            ->brandName('Espace gérant')
            ->colors(['primary' => Color::Amber])
            ->topNavigation()
            ->maxContentWidth(Width::ThreeExtraLarge)
            ->tenant(Tenant::class, slugAttribute: 'slug')
            ->tenantMiddleware([ApplyTenantContext::class], isPersistent: true)
            ->discoverPages(in: app_path('Filament/Gerant/Pages'), for: 'App\Filament\Gerant\Pages')
            ->homeUrl(fn () => Journee::getUrl())
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class]);
    }
}
