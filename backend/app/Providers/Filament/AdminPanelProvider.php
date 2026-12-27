<?php

namespace App\Providers\Filament;

use App\Filament\Pages\AiAssistant;
use App\Filament\Widgets\LeadsPerDayChart;
use App\Filament\Widgets\LeadStatsOverview;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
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
            // The motion player (drawn from src/scripts/motion, bundled by npm run build:motion) is only needed on the AI page.
            ->renderHook(PanelsRenderHook::BODY_END, fn () => view('filament.motion-script'), scopes: [AiAssistant::class])
            ->path('admin')
            ->login()
            ->brandName('Pitcar Academy')
            // The bell: new orders, payments and student messages (App\Services\Lms\TeamAlerts).
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            ->colors([
                'primary' => Color::hex('#CC0000'),
            ])
            // Online classes are sold and paid here; offline programs go through leads and consultants.
            ->navigationGroups(['Kelas online', 'Kelas offline', 'CS Bot Pitcar', 'Pengaturan'])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            // Pitcar CS Bot keeps its admin screens with the rest of its code, in app/CsBot.
            ->discoverResources(in: app_path('CsBot/Filament/Resources'), for: 'App\CsBot\Filament\Resources')
            ->discoverPages(in: app_path('CsBot/Filament/Pages'), for: 'App\CsBot\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                LeadStatsOverview::class,
                LeadsPerDayChart::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
