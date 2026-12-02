<?php

namespace Tests\Feature;

use App\Filament\Pages\CatalogMaintenance;
use App\Filament\Resources\AttributeDefinitions\AttributeDefinitionResource;
use App\Filament\Resources\AttributeDefinitions\Pages\ListAttributeDefinitions;
use App\Filament\Resources\AttributeGroups\AttributeGroupResource;
use App\Filament\Resources\AttributeGroups\Pages\ListAttributeGroups;
use App\Filament\Resources\CustomerGroups\CustomerGroupResource;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\LocalizedResource;
use App\Filament\Resources\ProductGalleryRecipes\Pages\ListProductGalleryRecipes;
use App\Filament\Resources\ProductGalleryRecipes\ProductGalleryRecipeResource;
use App\Filament\Resources\ProductGalleryRecipeVersions\ProductGalleryRecipeVersionResource;
use App\Filament\Resources\Purchases\Pages\ListPurchases;
use App\Filament\Resources\Purchases\PurchaseResource;
use App\Filament\Resources\Suppliers\Pages\ManageSuppliers;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The menu of the admin (decision of 2026-12-02). It had twenty-nine lines in six open groups
 * and the lines opened every day were lost among the ones opened once a month. Now the daily
 * ones stand at the top without a group, the rest is in three groups that start folded, and a
 * list that belongs to another one is opened from it by a button.
 */
class AdminMenuTest extends TestCase
{
    use RefreshDatabase;

    private const HELD = [
        AttributeDefinitionResource::class => AttributeGroupResource::class,
        PurchaseResource::class => SupplierResource::class,
        CustomerResource::class => CustomerGroupResource::class,
        ProductGalleryRecipeResource::class => ProductGalleryRecipeVersionResource::class,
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

    public function test_the_daily_lines_stand_at_the_top_and_the_rest_is_in_three_folded_groups(): void
    {
        $menu = collect(Filament::getNavigation())->map(fn (NavigationGroup $group): array => [
            'label' => $group->getLabel(),
            'folded' => $group->isCollapsed(),
            'lines' => collect($group->getItems())->map(fn (NavigationItem $item): string => $item->getLabel())->all(),
        ])->values()->all();

        $this->assertSame([
            ['label' => null, 'folded' => false, 'lines' => ['Инфопанель', 'Товары', 'Черновики', 'Склад', 'Закупки', 'Учёт', 'Клиенты']],
            ['label' => 'Каталог', 'folded' => true, 'lines' => ['Категории', 'Бренды', 'Характеристики']],
            ['label' => 'Поиск и AI', 'folded' => true, 'lines' => [
                'Домены источников', 'Рецепты галерей', 'Каталоги брендов', 'Справочники',
                'Попытки источников', 'AI-запуски', 'AI-операции', 'Telegram-журнал',
            ]],
            ['label' => 'Настройки', 'folded' => true, 'lines' => [
                'Состояние', 'AI', 'Telegram', 'Языки каталога', 'Сервисы', 'Витрина', 'Обзор БД', 'Очистка данных',
            ]],
        ], $menu);
    }

    public function test_the_menu_is_named_in_the_language_of_the_interface(): void
    {
        app()->setLocale('en');
        $lines = collect(Filament::getNavigation())->flatMap(fn (NavigationGroup $group): array => [
            $group->getLabel(), ...collect($group->getItems())->map(fn (NavigationItem $item): string => $item->getLabel())->all(),
        ])->filter()->all();

        $this->assertContains('Stock', $lines);
        $this->assertContains('Drafts', $lines);
        $this->assertSame([], array_values(array_filter($lines, fn (string $line): bool => preg_match('/\p{Cyrillic}/u', $line) === 1)));
    }

    public function test_a_list_that_left_the_menu_is_held_by_another_and_still_opens(): void
    {
        foreach (self::HELD as $holder => $held) {
            $this->assertSame($holder, $held::holder(), $held);
            $this->assertFalse($held::shouldRegisterNavigation(), $held);
            $this->assertTrue($holder::shouldRegisterNavigation(), $holder);
            $this->get($held::getUrl())->assertOk();
        }
        // Nothing is hidden by a switch of its own: what the menu lacks, some list holds.
        foreach (Filament::getResources() as $resource) {
            $this->assertTrue(is_subclass_of($resource, LocalizedResource::class), $resource);
            $this->assertSame($resource::holder() === null, $resource::shouldRegisterNavigation(), $resource);
        }
    }

    public function test_a_button_leads_from_a_list_to_the_one_it_holds_and_back(): void
    {
        $pages = [
            ListAttributeDefinitions::class => AttributeGroupResource::class,
            ListAttributeGroups::class => AttributeDefinitionResource::class,
            ListPurchases::class => SupplierResource::class,
            ManageSuppliers::class => PurchaseResource::class,
            ListCustomers::class => CustomerGroupResource::class,
            ListProductGalleryRecipes::class => ProductGalleryRecipeVersionResource::class,
        ];
        foreach ($pages as $page => $neighbour) {
            Livewire::test($page)
                ->assertActionVisible('open_'.class_basename($neighbour))
                ->assertActionHasUrl('open_'.class_basename($neighbour), $neighbour::getUrl())
                ->assertActionHasLabel('open_'.class_basename($neighbour), $neighbour::getNavigationLabel());
        }
    }

    public function test_on_the_page_of_a_held_list_its_holder_stays_lit_in_the_menu(): void
    {
        foreach (self::HELD as $holder => $held) {
            $patterns = $holder::getNavigationItemActiveRoutePattern();

            $this->assertTrue(str($held::getRouteBaseName().'.index')->is($patterns), $held);
            $this->assertTrue(str($holder::getRouteBaseName().'.index')->is($patterns), $holder);
            $this->assertFalse(str($held::getRouteBaseName().'.index')->is($held === SupplierResource::class
                ? CustomerResource::getNavigationItemActiveRoutePattern()
                : PurchaseResource::getNavigationItemActiveRoutePattern()), $held);
        }
    }

    public function test_only_the_group_of_the_open_page_is_unfolded_whatever_the_browser_remembers(): void
    {
        $written = function (string $url): array {
            $page = $this->get($url)->assertOk()->getContent();
            $this->assertSame(1, preg_match("/localStorage\\.setItem\\('collapsedGroups', JSON\\.stringify\\(JSON\\.parse\\('(.*?)'\\)\\)\\)/", $page, $found, PREG_OFFSET_CAPTURE), $url);
            // The sidebar reads its memory in a script after the menu: the writing has to stand before it.
            $this->assertLessThan(strpos($page, 'fi-sidebar-nav-groups'), $found[0][1], $url);

            return json_decode(json_decode('"'.$found[1][0].'"'), true);
        };

        $this->assertSame(['Каталог', 'Поиск и AI', 'Настройки'], $written('/admin'));
        $this->assertSame(['Каталог', 'Поиск и AI', 'Настройки'], $written(PurchaseResource::getUrl()));
        $this->assertSame(['Поиск и AI', 'Настройки'], $written(AttributeDefinitionResource::getUrl()));
        // A held list is a page of its holder's group.
        $this->assertSame(['Поиск и AI', 'Настройки'], $written(AttributeGroupResource::getUrl()));
        $this->assertSame(['Каталог', 'Настройки'], $written(ProductGalleryRecipeVersionResource::getUrl()));
        $this->assertSame(['Каталог', 'Поиск и AI'], $written(CatalogMaintenance::getUrl()));
    }
}
