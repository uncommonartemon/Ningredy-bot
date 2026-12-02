<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\Login;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Support\SearchHint;
use App\Http\Middleware\SetAdminLocale;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Schemas\Components\Section;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function boot(): void
    {
        // Operator decision 2026-10-21: 50 rows by default. "All" crashed the AI
        // runs list (4,431 rows, 72 MB of HTML) and cannot scale with the catalog.
        Table::configureUsing(fn (Table $table): Table => $table
            ->paginationPageOptions([25, 50, 100, 'all'])
            ->defaultPaginationPageOption(50)
            ->persistRecordsPerPageInSession(false)
            // A list's search box names the columns it looks at, instead of a bare «Поиск» (SearchHint).
            ->searchPlaceholder(fn (HasTable $livewire): string => SearchHint::of($livewire->getTable())));
        // The product page's compact sections, everywhere in the panel.
        Section::configureUsing(fn (Section $section): Section => $section->compact());
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->brandName('Ningredy')
            ->favicon('/favicon.svg')
            ->colors([
                'primary' => Color::Amber,
            ])
            ->sidebarCollapsibleOnDesktop()
            ->unsavedChangesAlerts()
            // The menu (decision of 2026-12-02): what is opened every day stands at the top without
            // a group - products, drafts, stock, purchases, the books, customers. Everything else
            // is in three folded groups, and only the group of the open page is unfolded; a list
            // that belongs to another (the groups of characteristics, the suppliers) is reached
            // by a button on that one.
            ->navigationGroups([
                NavigationGroup::make()->label(fn (): string => __('Каталог'))->collapsed(),
                NavigationGroup::make()->label(fn (): string => __('Поиск и AI'))->collapsed(),
                NavigationGroup::make()->label(fn (): string => __('Настройки'))->collapsed(),
            ])
            // Which groups are folded is said by the page, not by what the browser remembers.
            ->renderHook(PanelsRenderHook::SIDEBAR_NAV_START, fn () => view('filament.scripts.menu-layout'))
            ->userMenuItems([
                fn () => Action::make('localeRu')->label('Русский')->icon('heroicon-o-language')
                    ->url(route('admin.locale', ['locale' => 'ru']))->postToUrl(),
                fn () => Action::make('localeCs')->label('Čeština')->icon('heroicon-o-language')
                    ->url(route('admin.locale', ['locale' => 'cs']))->postToUrl(),
                fn () => Action::make('localeUk')->label('Українська')->icon('heroicon-o-language')
                    ->url(route('admin.locale', ['locale' => 'uk']))->postToUrl(),
                fn () => Action::make('localeEn')->label('English')->icon('heroicon-o-language')
                    ->url(route('admin.locale', ['locale' => 'en']))->postToUrl(),
            ])
            ->maxContentWidth(Width::Full)
            ->renderHook(PanelsRenderHook::STYLES_AFTER, fn () => view('filament.styles.search'))
            ->renderHook(PanelsRenderHook::STYLES_AFTER,
                fn () => view('filament.styles.compact-products-table'), scopes: [ListProducts::class])
            ->renderHook(PanelsRenderHook::STYLES_AFTER,
                fn () => view('filament.styles.compact-product-attributes'), scopes: [CreateProduct::class, EditProduct::class])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([])
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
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
            ])
            ->middleware([SetAdminLocale::class], isPersistent: true);
    }
}
