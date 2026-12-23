<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\ManageCatalogSettings;
use App\Filament\Pages\StorefrontShowcasePage;
use App\Models\Category;
use App\Models\Product;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\CatalogPortion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Tools\Request as ToolRequest;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-05: the catalog comes in portions of a size the shop sets (admin
 * «Настройки → Витрина», or the chat), in place of numbered pages and the visitor's page size.
 * The page joins each next portion to the products it already shows.
 */
class CatalogPortionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_catalog_shows_one_portion_of_the_shops_size_and_names_the_next_one(): void
    {
        $this->assertSame(24, CatalogPortion::size());
        CatalogPortion::save(6);
        $ids = $this->products(14);

        $page = $this->get('/catalog?sort=title')->assertOk()->viewData('page');

        $this->assertSame(array_slice($ids, 0, 6), array_column($page['props']['products']['data'], 'id'));
        $this->assertSame(14, $page['props']['products']['total']);
        $this->assertSame(['pageName' => 'page', 'previousPage' => null, 'nextPage' => 2, 'currentPage' => 1, 'reset' => false], $page['scrollProps']['products']);
        // The visitor no longer chooses the size: the old parameter changes nothing and leaves the address.
        $old = $this->get('/catalog?sort=title&per_page=50')->assertOk()->viewData('page');
        $this->assertCount(6, $old['props']['products']['data']);
        $this->assertSame('/catalog?sort=title', $old['url']);
        $this->assertArrayNotHasKey('per_page', $old['props']['filters']);
    }

    public function test_the_next_portion_is_asked_for_alone_and_joins_the_products_already_shown(): void
    {
        CatalogPortion::save(6);
        $ids = $this->products(14);

        $next = $this->portion('/catalog?sort=title&page=2')->assertOk()->json();

        $this->assertSame(array_slice($ids, 6, 6), array_column($next['props']['products']['data'], 'id'));
        // Joined to the list by product, so one that moved between portions meanwhile is not shown twice.
        $this->assertContains('products.data', $next['mergeProps']);
        $this->assertContains('products.data.id', $next['matchPropsOn']);
        $this->assertSame(3, $next['scrollProps']['products']['nextPage']);
        // The filters' counts are not read again for a portion.
        $this->assertArrayNotHasKey('facets', $next['props']);

        $last = $this->portion('/catalog?sort=title&page=3')->assertOk()->json();
        $this->assertSame(array_slice($ids, 12), array_column($last['props']['products']['data'], 'id'));
        $this->assertNull($last['scrollProps']['products']['nextPage']);
    }

    public function test_a_change_of_filters_starts_the_list_again(): void
    {
        CatalogPortion::save(6);
        $this->products(14);

        $fresh = $this->portion('/catalog?sort=price_desc', ['X-Inertia-Partial-Data' => 'products,filters,facets', 'X-Inertia-Reset' => 'products'])->assertOk()->json();

        $this->assertCount(6, $fresh['props']['products']['data']);
        $this->assertNotContains('products.data', $fresh['mergeProps'] ?? []);
        $this->assertTrue($fresh['scrollProps']['products']['reset']);
        $this->assertArrayHasKey('facets', $fresh['props']);
    }

    public function test_an_address_past_the_last_portion_opens_the_catalog_from_its_beginning(): void
    {
        CatalogPortion::save(6);
        $this->products(8);

        $this->get('/catalog?sort=title&page=9')->assertRedirect('/catalog?sort=title');
        // A page that asks for one more portion after the catalog got shorter is told there is no more.
        $none = $this->portion('/catalog?sort=title&page=9')->assertOk()->json();
        $this->assertSame([], $none['props']['products']['data']);
        $this->assertNull($none['scrollProps']['products']['nextPage']);
        // An empty catalog is its own first portion, not a redirect.
        Product::query()->delete();
        $this->get('/catalog')->assertOk();
    }

    public function test_the_admin_page_saves_the_portion_and_refuses_one_outside_the_range(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));

        Livewire::test(StorefrontShowcasePage::class)->assertSet('data.portion', 24)
            ->set('data.portion', 36)->call('save')->assertHasNoErrors();
        $this->assertSame(36, CatalogPortion::size());

        Livewire::test(StorefrontShowcasePage::class)->assertSet('data.portion', 36)
            ->set('data.portion', 3)->call('save')->assertHasErrors(['data.portion']);
        Livewire::test(StorefrontShowcasePage::class)->set('data.portion', 600)->call('save')->assertHasErrors(['data.portion']);
        $this->assertSame(36, CatalogPortion::size());
    }

    public function test_the_chat_reads_and_changes_the_portion_through_the_same_setting(): void
    {
        $tool = new ManageCatalogSettings(TelegramUpdate::query()->create(['update_id' => 99151, 'telegram_user_id' => '1',
            'chat_id' => '1', 'text' => 'catalog', 'payload' => [], 'status' => 'processing']));
        $call = fn (array $arguments): array => json_decode((string) $tool->handle(new ToolRequest($arguments)), true);

        $this->assertSame(24, $call(['action' => 'show'])['portion']);
        $set = $call(['action' => 'set', 'portion' => 12]);
        $this->assertTrue($set['ok']);
        $this->assertSame(24, $set['before']);
        $this->assertSame(12, $set['portion']);
        $this->assertSame(12, CatalogPortion::size());

        $wrong = $call(['action' => 'set', 'portion' => 500]);
        $this->assertFalse($wrong['ok']);
        $this->assertStringContainsString('500', $wrong['error']);
        $this->assertFalse($call(['action' => 'set'])['ok']);
        $this->assertSame(12, CatalogPortion::size());
    }

    public function test_the_assistant_has_the_catalog_tool_and_knows_when_to_use_it(): void
    {
        $agent = new ServerAssistantAgent(new TelegramUpdate);

        $this->assertContains(ManageCatalogSettings::class, collect($agent->tools())->map(fn (object $tool): string => $tool::class)->all());
        $this->assertStringContainsString('ManageCatalogSettings', (string) $agent->instructions());
    }

    /** A request as the page sends it for a portion: for this page only, for the named props. */
    private function portion(string $address, array $headers = []): TestResponse
    {
        $version = $this->get('/catalog')->viewData('page')['version'];

        return $this->get($address, ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Component' => 'Catalog/Index',
            'X-Inertia-Partial-Data' => 'products', 'X-Inertia-Infinite-Scroll-Merge-Intent' => 'append', ...$headers]);
    }

    /** @return list<int> the ids of that many products on sale, in the order of their titles */
    private function products(int $count): array
    {
        $category = Category::query()->where('slug', 'laptops')->value('id');

        return collect(range(1, $count))->map(function (int $number) use ($category): int {
            $product = Product::query()->create(['category_id' => $category, 'title' => sprintf('Laptop %02d', $number),
                'slug' => "laptop-{$number}", 'product_type' => 'laptop', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);
            $product->variants()->create(['quantity' => 1, 'name' => 'Base', 'price' => 1000 + $number, 'currency' => 'CZK',
                'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true]);

            return $product->id;
        })->all();
    }
}
