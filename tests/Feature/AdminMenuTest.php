<?php

namespace Tests\Feature;

use App\Filament\Clusters\Catalog;
use App\Filament\Clusters\Clients;
use App\Filament\Clusters\Journal;
use App\Filament\Clusters\Search;
use App\Filament\Clusters\Section;
use App\Filament\Clusters\Settings;
use App\Filament\Clusters\Stock;
use App\Filament\Pages\Accounting;
use App\Filament\Pages\BotStatus;
use App\Filament\Pages\CatalogMaintenance;
use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\Categories\Pages\ListCategories;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\ProductDrafts\ProductDraftResource;
use App\Filament\Resources\ProductGalleryRecipes\ProductGalleryRecipeResource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\ProductSourceDomains\Pages\ListProductSourceDomains;
use App\Filament\Resources\StockUnits\Pages\ListStockUnits;
use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Filament\Resources\Suppliers\Pages\ManageSuppliers;
use App\Filament\Resources\TelegramUpdates\Pages\ListTelegramUpdates;
use App\Filament\Resources\TelegramUpdates\TelegramUpdateResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductGalleryRecipe;
use App\Models\User;
use Filament\Clusters\Cluster;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Dashboard;
use Filament\Resources\Resource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The menu of the admin (decision of 2026-12-02). It had twenty-nine lines; folding them into
 * groups left every one of them there, one press further. Now it is nine lines without groups:
 * the dashboard, products, drafts and six sections. A section opens its first page, and its
 * pages stand as tabs above the page.
 */
class AdminMenuTest extends TestCase
{
    use RefreshDatabase;

    /** The first page of each section, and the tabs every page of the section shows. */
    private const SECTIONS = [
        Stock::class => [ListStockUnits::class, ['Единицы склада', 'Закупки', 'Заявки на выкуп', 'Продажи', 'Учёт', 'Поставщики']],
        Clients::class => [ListCustomers::class, ['Клиенты', 'Группы клиентов', 'Корзины']],
        Catalog::class => [ListCategories::class, ['Категории', 'Бренды', 'Характеристики', 'Группы характеристик']],
        Search::class => [ListProductSourceDomains::class, ['Домены источников', 'Рецепты галерей', 'Версии рецептов', 'Каталоги брендов', 'Справочники']],
        Journal::class => [ListTelegramUpdates::class, ['Telegram-журнал', 'AI-запуски', 'AI-операции', 'Попытки источников']],
        Settings::class => [BotStatus::class, ['Состояние', 'AI', 'Telegram', 'Языки каталога', 'Сервисы', 'Витрина', 'Выкуп', 'Обзор БД', 'Очистка данных']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        app()->setLocale('ru');
    }

    public function test_the_menu_is_nine_lines_without_a_single_group(): void
    {
        $menu = collect(Filament::getNavigation())->map(fn (NavigationGroup $group): array => [
            'group' => $group->getLabel(),
            'lines' => collect($group->getItems())->map(fn (NavigationItem $item): string => $item->getLabel())->all(),
        ])->values()->all();

        $this->assertSame([[
            'group' => null,
            'lines' => ['Инфопанель', 'Товары', 'Черновики', 'Склад', 'Клиенты', 'Каталог', 'Поиск', 'Журнал', 'Настройки'],
        ]], $menu);
    }

    public function test_the_pages_of_a_section_stand_as_tabs_in_one_row(): void
    {
        foreach (self::SECTIONS as $section => [$page, $tabs]) {
            $shown = Livewire::test($page)->instance()->getCachedSubNavigation();

            $this->assertSame($tabs, $this->labels($shown), $section);
            // A tab is a name: with pictures the eight tabs of the settings did not fit a laptop's screen.
            $this->assertSame([], collect($shown)->flatMap(fn (NavigationGroup $group): array => $group->getItems())
                ->filter(fn (NavigationItem $item): bool => $item->getIcon() !== null)->map(fn (NavigationItem $item): string => $item->getLabel())->values()->all(), $section);
            // A named group among the tabs would be drawn as a menu that drops down.
            $this->assertSame([null], collect($shown)->map(fn (NavigationGroup $group): ?string => $group->getLabel())->values()->all(), $section);
        }
        // Any page of a section shows the same row, not only its first one.
        $this->assertSame(self::SECTIONS[Stock::class][1], $this->labels(Livewire::test(ManageSuppliers::class)->instance()->getCachedSubNavigation()));
        $this->assertSame(self::SECTIONS[Stock::class][1], $this->labels(Livewire::test(Accounting::class)->instance()->getCachedSubNavigation()));
        $this->assertSame(self::SECTIONS[Settings::class][1], $this->labels(Livewire::test(CatalogMaintenance::class)->instance()->getCachedSubNavigation()));
    }

    public function test_a_line_of_the_menu_opens_the_first_page_of_its_section(): void
    {
        foreach (self::SECTIONS as $section => [$page]) {
            $this->assertSame($page::getUrl(), $section::getNavigationUrl(), $section);
            // The section's own address is not a page: it leads to the same place.
            $this->get($section::getUrl())->assertRedirect($page::getUrl());
        }
    }

    public function test_the_page_is_drawn_with_its_tabs_and_only_its_own_line_of_the_menu_is_lit(): void
    {
        $page = $this->get(CategoryResource::getUrl())->assertOk()->getContent();

        $this->assertStringContainsString('fi-page-sub-navigation-tabs', $page);
        foreach (self::SECTIONS[Catalog::class][1] as $tab) {
            $this->assertStringContainsString($tab, $page);
        }
        foreach (array_keys(self::SECTIONS) as $section) {
            $this->assertNotEmpty($section::pages()->all(), $section);
            foreach ($section::pages() as $member) {
                $route = is_subclass_of($member, Resource::class) ? $member::getRouteBaseName().'.index' : $member::getRouteName();
                foreach (array_keys(self::SECTIONS) as $line) {
                    $this->assertSame($line === $section, str($route)->is($line::getNavigationItemActiveRoutePattern()), "{$member} / {$line}");
                }
            }
        }
    }

    public function test_a_page_keeps_the_address_it_had_before_it_joined_a_section(): void
    {
        // The chat's buttons and a browser's bookmarks name these addresses.
        foreach (['/admin/categories', '/admin/stock-units', '/admin/purchases', '/admin/accounting', '/admin/customers',
            '/admin/attribute-definitions', '/admin/reference-sites', '/admin/ai-runs', '/admin/telegram-updates',
            '/admin/ai-settings-page', '/admin/telegram-settings', '/admin/database-browser'] as $address) {
            $this->get($address)->assertOk();
        }
        $this->assertStringEndsWith('/admin/categories', CategoryResource::getUrl());
        $this->assertStringEndsWith('/admin/accounting', Accounting::getUrl());
    }

    public function test_every_page_of_the_panel_is_a_line_of_the_menu_or_a_tab_of_a_section(): void
    {
        foreach (Filament::getResources() as $resource) {
            $this->assertTrue(
                in_array($resource, [ProductResource::class, ProductDraftResource::class], true) || is_subclass_of((string) $resource::getCluster(), Section::class),
                "{$resource} is neither a line of the menu nor a page of a section",
            );
            $this->assertTrue($resource::shouldRegisterNavigation(), $resource);
            $this->assertNull($resource::getNavigationGroup(), $resource);
        }
        foreach (Filament::getPages() as $page) {
            $this->assertTrue(
                is_a($page, Dashboard::class, true) && $page::getCluster() === null && $page !== Accounting::class
                    || is_subclass_of($page, Cluster::class)
                    || is_subclass_of((string) $page::getCluster(), Section::class),
                "{$page} is neither a line of the menu nor a page of a section",
            );
        }
    }

    public function test_a_number_on_a_page_of_a_section_is_seen_on_its_line_of_the_menu(): void
    {
        $this->assertNull(Stock::getNavigationBadge());
        $this->assertNull(Search::getNavigationBadge());
        $this->assertNull(Journal::getNavigationBadge());

        $this->seedAttention();

        $this->assertNotNull(StockUnitResource::getNavigationBadge());
        $this->assertSame(StockUnitResource::getNavigationBadge(), Stock::getNavigationBadge());
        $this->assertSame(StockUnitResource::getNavigationBadgeColor(), Stock::getNavigationBadgeColor());
        $this->assertSame(StockUnitResource::getNavigationBadgeTooltip(), Stock::getNavigationBadgeTooltip());
        $this->assertNotNull(ProductGalleryRecipeResource::getNavigationBadge());
        $this->assertSame(ProductGalleryRecipeResource::getNavigationBadge(), Search::getNavigationBadge());
        $this->assertSame(ProductGalleryRecipeResource::getNavigationBadgeColor(), Search::getNavigationBadgeColor());
        $this->assertNull(Journal::getNavigationBadge());
    }

    public function test_the_menu_and_the_tabs_are_named_in_the_language_of_the_interface(): void
    {
        app()->setLocale('en');
        $names = collect(Filament::getNavigation())->flatMap(fn (NavigationGroup $group): array => $this->labels([$group]))->all();
        foreach (self::SECTIONS as [$page]) {
            $names = [...$names, ...$this->labels(Livewire::test($page)->instance()->getCachedSubNavigation())];
        }

        $this->assertContains('Stock', $names);
        $this->assertContains('Log', $names);
        $this->assertContains('Stock units', $names);
        $this->assertSame([], array_values(array_filter($names, fn (string $name): bool => preg_match('/\p{Cyrillic}/u', $name) === 1)));
        // The crumb above a page of a section names the section in the same language.
        $this->assertSame('Log', Journal::getClusterBreadcrumb());
        $this->assertStringContainsString('Log', $this->get(TelegramUpdateResource::getUrl())->assertOk()->getContent());
    }

    /** A unit in stock without a purchase price and a recipe that is still learning: each makes its page show a number. */
    private function seedAttention(): void
    {
        $product = Product::query()->create(['title' => 'Laptop', 'category_id' => Category::query()->where('slug', 'laptops')->value('id'),
            'product_type' => 'laptop', 'status' => 'published', 'is_active' => true]);
        // A configuration with one item makes one unit in stock, and nobody has said what it cost.
        $product->variants()->create(['condition' => 'new', 'price' => 1000, 'currency' => 'CZK', 'quantity' => 1,
            'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true]);
        ProductGalleryRecipe::query()->create(['domain' => 'shop.example', 'path_pattern' => '*', 'status' => 'learning']);
    }

    /**
     * @param  array<NavigationGroup>  $groups
     * @return list<string>
     */
    private function labels(array $groups): array
    {
        return collect($groups)
            ->flatMap(fn (NavigationGroup $group): array => collect($group->getItems())->map(fn (NavigationItem $item): string => $item->getLabel())->all())
            ->values()
            ->all();
    }
}
