<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupPrice;
use App\Models\Product;
use App\Services\Catalog\StorefrontHome;
use App\Services\Catalog\StorefrontShowcase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StorefrontHomeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_start_page_shows_the_catalog_as_it_is(): void
    {
        $lenovo = Brand::query()->create(['name' => 'Lenovo', 'slug' => 'lenovo']);
        $asus = Brand::query()->create(['name' => 'ASUS', 'slug' => 'asus']);
        $laptop = $this->product('ThinkPad E14', 'laptops', $lenovo, 24990, 'laptop', photo: true);
        $this->product('Zenbook 14', 'laptops', $asus, 31990, 'laptop', stock: 'preorder');
        // Sold out: not on the site until units come (decision of 2026-12-23).
        $this->product('Sold-out laptop', 'laptops', $lenovo, 1990, 'laptop', stock: 'out_of_stock', photo: true);
        $this->product('Samsung 990 Pro', 'components', null, 3490, 'component', photo: true);
        // Taken off sale: it sleeps, so the start page does not count or show it.
        $this->product('Sleeping laptop', 'laptops', $lenovo, 990, 'laptop', active: false, photo: true);

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Home')
            // With nothing chosen in the admin, a laptop with a photo leads the screen even when a component is newer.
            ->where('screen.0.id', $laptop->id)
            ->has('screen', 2)
            ->has('arrivals', 3)
            ->where('stats.products', 3)
            ->where('stats.in_stock', 2)
            // The lowest price the visitor can open: the sleeping one is not on the site.
            ->where('stats.lowest', ['price' => 3490, 'currency' => 'CZK'])
            ->missing('stats.brands')
            // The kinds of goods are the board every page carries; the page has no list of its own beside it.
            ->missing('categories')
            ->where('board.kinds.0.slug', 'laptops')
            ->where('board.kinds.0.count', 2)
            ->where('board.kinds.0.lowest', ['price' => 24990, 'currency' => 'CZK'])
            // A category names its icon: its own, then its address.
            ->where('board.kinds.0.icons', ['laptop', 'laptops'])
            ->where('board.kinds.1.slug', 'components')
            ->where('board.kinds.1.lowest', ['price' => 3490, 'currency' => 'CZK'])
            ->where('brands', [['name' => 'ASUS', 'count' => 1], ['name' => 'Lenovo', 'count' => 1]])
            // Fewer than six priced products give no price ranges rather than thin ones.
            ->where('budgets', null)
            ->etc());
    }

    public function test_the_ways_into_the_catalog_count_what_their_links_open(): void
    {
        $this->product('ThinkPad T480 restored', 'laptops', null, 6990, 'laptop', condition: 'refurbished');
        $this->product('Latitude 7490 used', 'laptops', null, 5490, 'laptop', condition: 'used');
        $this->product('ThinkPad E14 Gen 5', 'laptops', null, 18990, 'laptop');
        $this->product('Samsung PM9A1 used', 'components', null, 1290, 'component', condition: 'used');
        $this->product('Kingston Fury 16GB', 'components', null, 890, 'component');
        // A part without a price is not on the site (decision of 2026-12-19): no way counts it, no link opens it.
        $this->product('Unpriced part', 'components', null, null, 'component');
        $this->product('Sleeping restored', 'laptops', null, 990, 'laptop', active: false, condition: 'refurbished');

        $ways = $this->get('/')->assertOk()->viewData('page')['props']['ways'];

        $this->assertSame(['restored', 'new', 'parts'], array_column($ways, 'key'));
        $this->assertSame([3, 2, 2], array_column($ways, 'count'));
        $this->assertSame([['price' => 1290.0, 'currency' => 'CZK'], ['price' => 890.0, 'currency' => 'CZK'], ['price' => 890.0, 'currency' => 'CZK']],
            array_column($ways, 'lowest'));
        // Restored is every condition but new that the catalog actually holds.
        parse_str(parse_url($ways[0]['href'], PHP_URL_QUERY), $restored);
        $this->assertSame(['condition' => ['used', 'refurbished']], $restored);
        // Each link opens exactly the products its way counted.
        foreach ($ways as $way) {
            $this->get($way['href'])->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('Catalog/Index')->where('products.total', $way['count'])->etc());
        }
    }

    public function test_a_way_with_nothing_in_it_is_left_out(): void
    {
        $this->product('ThinkPad E14 Gen 5', 'laptops', null, 18990, 'laptop', photo: true);
        $this->product('ThinkPad X1', 'laptops', null, 24990, 'laptop');

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('ways', [['key' => 'new', 'count' => 2, 'lowest' => ['price' => 18990, 'currency' => 'CZK'], 'href' => '/catalog?condition%5B0%5D=new']])
            ->etc());
    }

    public function test_products_without_a_price_give_the_start_page_nothing_to_show(): void
    {
        // Neither nothing nor zero is a price, and a product without one is not on the site (decision of 2026-12-19):
        // the start page knows none of them, so it shows no product and no price it cannot open.
        $this->product('ThinkPad E14 Gen 5', 'laptops', null, null, 'laptop', photo: true);
        $this->product('ThinkPad X1', 'laptops', null, 0, 'laptop', photo: true);

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('screen', [])->where('arrivals', [])->where('ways', [])->where('picks', [])->where('board.kinds', [])
            ->where('stats.products', 0)->where('stats.lowest', null)
            ->etc());
    }

    public function test_the_screen_and_the_row_leave_out_a_product_without_a_price(): void
    {
        $older = $this->product('ThinkPad E14', 'laptops', null, 24990, 'laptop', photo: true);
        $part = $this->product('Samsung 990 Pro', 'components', null, 3490, 'component', photo: true);
        // The newest laptop has no price yet: the site does not show it (decision of 2026-12-19).
        $unpriced = $this->product('Latitude without a price', 'laptops', null, null, 'laptop', photo: true);

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('screen', fn ($screen) => collect($screen)->pluck('id')->all() === [$older->id, $part->id])
            // The row of new products is the catalog's own order and keeps it.
            ->where('arrivals', fn ($arrivals) => collect($arrivals)->pluck('id')->all() === [$part->id, $older->id])
            ->etc());

        // The price of a product may stand on a configuration that is not its first one: the screen shows that one.
        $second = $this->product('Vivobook priced by its second configuration', 'laptops', null, null, 'laptop', photo: true);
        $priced = $second->variants()->create(['quantity' => 1, 'name' => '16 GB', 'price' => 15990, 'currency' => 'CZK', 'condition' => 'new',
            'stock_status' => 'in_stock', 'is_active' => true]);

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('screen', fn ($screen) => collect($screen)->pluck('id')->all() === [$second->id, $older->id, $part->id])
            ->where('screen.0.price', 15990)
            ->where('screen.0.variant_id', $priced->id)
            ->etc());

        // Chosen by the shop, it is still skipped while it has no price, as one without a photo is; priced, it leads.
        StorefrontShowcase::save([$unpriced->id]);

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('screen', fn ($screen) => collect($screen)->pluck('id')->all() === [$second->id, $older->id, $part->id])
            ->etc());
        $unpriced->variants()->update(['price' => 21990]);
        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('screen', fn ($screen) => collect($screen)->pluck('id')->all() === [$unpriced->id, $second->id, $older->id])
            ->where('screen.0.price', 21990)
            ->etc());
    }

    public function test_prices_in_more_than_one_currency_give_no_lowest_price(): void
    {
        $this->product('ThinkPad E14 Gen 5', 'laptops', null, 18990, 'laptop');
        $this->product('ThinkPad X1', 'laptops', null, 900, 'laptop', currency: 'EUR');
        $this->product('Kingston Fury 16GB', 'components', null, 890, 'component');

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('stats.lowest', null)
            ->where('board.kinds.0.lowest', null)
            // A slice in one currency keeps its price.
            ->where('board.kinds.1.lowest', ['price' => 890, 'currency' => 'CZK'])
            ->etc());
    }

    public function test_the_showcase_leads_the_screen_and_the_row_in_the_shops_order(): void
    {
        $newest = [];
        foreach (range(1, 4) as $number) {
            $newest[] = $this->product("Laptop {$number}", 'laptops', null, 20000 + $number, 'laptop', photo: true);
        }
        $part = $this->product('Chosen part', 'components', null, 1290, 'component', photo: true);
        $first = $newest[0];
        $asleep = $this->product('Chosen asleep', 'laptops', null, 9990, 'laptop', active: false, photo: true);
        $photoless = $this->product('Chosen without a photo', 'laptops', null, 9990, 'laptop');
        $deleted = $this->product('Chosen and deleted', 'laptops', null, 9990, 'laptop', photo: true);
        StorefrontShowcase::save([$part->id, $asleep->id, $photoless->id, $deleted->id, $first->id]);
        $deleted->delete();

        // A deleted product drops out of the list by itself; the sleeping and photo-less ones stay chosen.
        $this->assertSame([$part->id, $asleep->id, $photoless->id, $first->id], StorefrontShowcase::ids());

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            // Chosen and shown first, in order; then the newest laptops with photos; nothing twice.
            ->where('screen', fn ($screen) => collect($screen)->pluck('id')->all() === [$part->id, $first->id, $newest[3]->id])
            ->where('arrivals', fn ($arrivals) => collect($arrivals)->pluck('id')->all()
                === [$part->id, $first->id, $photoless->id, $newest[3]->id, $newest[2]->id, $newest[1]->id])
            ->etc());
    }

    public function test_the_showcase_takes_at_most_twelve_existing_products(): void
    {
        $products = collect(range(1, 13))->map(fn (int $number): Product => $this->product("Laptop {$number}", 'laptops', null, 1000, 'laptop'));

        try {
            StorefrontShowcase::save($products->pluck('id')->all());
            $this->fail('Thirteen products were accepted.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('12', $exception->getMessage());
        }
        try {
            StorefrontShowcase::save([$products[0]->id, 999999]);
            $this->fail('A missing product was accepted.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('999999', $exception->getMessage());
        }
        $this->assertNull(AppSetting::valueFor(StorefrontShowcase::SETTING));

        $this->assertSame([$products[1]->id, $products[0]->id], StorefrontShowcase::save([(string) $products[1]->id, $products[0]->id, $products[1]->id]));
        $this->assertSame(json_encode([$products[1]->id, $products[0]->id]), AppSetting::valueFor(StorefrontShowcase::SETTING));
        // Clearing the list gives the page back its own choice.
        $this->assertSame([], StorefrontShowcase::save([]));
        $this->assertNull(AppSetting::valueFor(StorefrontShowcase::SETTING));
    }

    public function test_price_ranges_cut_the_shops_own_prices_into_thirds(): void
    {
        foreach ([9990, 12490, 18990, 23990, 31990, 45990] as $number => $price) {
            $this->product("Laptop {$number}", 'laptops', null, $price, 'laptop');
        }

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('budgets.currency', 'CZK')
            ->where('budgets.ranges', [
                ['min' => null, 'max' => 19000, 'count' => 3],
                ['min' => 19000, 'max' => 32000, 'count' => 2],
                ['min' => 32000, 'max' => null, 'count' => 1],
            ])
            ->where('stats.lowest', ['price' => 9990, 'currency' => 'CZK'])
            ->etc());
    }

    public function test_every_kind_of_the_board_brings_its_cheapest_its_middle_and_its_dearest_product(): void
    {
        $this->partsWithKinds();
        $drives = [];
        foreach ([2990, 990, 7990, 1990, 1490] as $price) {
            $drives[$price] = $this->product("Drive for {$price}", 'ssd', null, $price, 'component', photo: true)->id;
        }
        // None of these is a row of the window: without a photo, off sale, without a price.
        $this->product('Drive without a photo', 'ssd', null, 90, 'component');
        $this->product('Sleeping drive', 'ssd', null, 80, 'component', active: false, photo: true);
        $this->product('Drive without a price', 'ssd', null, null, 'component', photo: true);
        // Two products are two rows and one is one row: nothing is shown twice within a kind.
        $modules = [$this->product('Module 8 GB', 'ram', null, 500, 'component', photo: true)->id, $this->product('Module 16 GB', 'ram', null, 9000, 'component', photo: true)->id];
        $laptop = $this->product('ThinkPad E14', 'laptops', null, 24990, 'laptop', photo: true)->id;
        // A kind whose products have no photos is named and has nothing to show.
        $this->product('Watch', 'other-tech', null, 3990, 'other');

        $props = $this->get('/')->assertOk()->viewData('page')['props'];
        $picks = array_map(fn (array $cards): array => array_column($cards, 'id'), $props['picks']);

        $this->assertEqualsCanonicalizing(array_column($props['board']['kinds'], 'slug'), array_keys($picks));
        $this->assertSame([$drives[990], $drives[1990], $drives[7990]], $picks['ssd']);
        $this->assertSame($modules, $picks['ram']);
        $this->assertSame([$laptop], $picks['laptops']);
        $this->assertSame([], $picks['other-tech']);
        // The shelf over the kinds shows the products of all of them: seven, the fourth by price in the middle.
        $this->assertSame([$modules[0], $drives[1990], $modules[1]], $picks['components']);
        // A row carries what the window shows and nothing else.
        $this->assertSame(['id', 'url', 'title', 'translations', 'brand', 'price', 'own_price', 'price_from', 'currency', 'stock_status', 'image'],
            array_keys($props['picks']['ssd'][0]));
        $this->assertSame('/storage/products/drive-for-990/1.webp', $props['picks']['ssd'][0]['image']);
    }

    public function test_a_product_with_several_offers_stands_in_its_kind_by_the_price_the_catalog_sorts_by(): void
    {
        $several = $this->product('ThinkPad with two offers', 'laptops', null, 30000, 'laptop', photo: true);
        // Each offer has a unit: without one it is not on the site (decision of 2026-12-23, «What is not in stock is not on the site»).
        $several->variants()->create(['quantity' => 1, 'name' => 'Used', 'price' => 9000, 'currency' => 'CZK', 'condition' => 'used', 'stock_status' => 'in_stock', 'is_active' => true]);
        $middle = $this->product('ThinkPad E14', 'laptops', null, 12000, 'laptop', photo: true);
        $dearest = $this->product('ThinkPad X1', 'laptops', null, 20000, 'laptop', photo: true);

        $picks = $this->get('/')->assertOk()->viewData('page')['props']['picks']['laptops'];

        $this->assertSame([$several->id, $middle->id, $dearest->id], array_column($picks, 'id'));
        $this->assertSame([9000.0, true], [$picks[0]['price'], $picks[0]['price_from']]);
        $sorted = $this->get('/catalog?category=laptops&sort=price_asc')->viewData('page')['props']['products']['data'];
        $this->assertSame(array_column($sorted, 'id'), array_column($picks, 'id'));
    }

    public function test_the_three_of_a_kind_are_chosen_among_the_products_whose_own_offer_has_a_photo(): void
    {
        // Photos of the white configuration do not show the black one that is sold for less (OfferPhotos): such a card has
        // no picture. The window takes the cheapest, the middle and the dearest of the others, not what is left of three.
        foreach ([1000, 3500, 4000, 9000] as $price) {
            $laptop = $this->product("Laptop in two colours for {$price}", 'laptops', null, $price, 'laptop');
            $laptop->variants()->update(['color' => 'black']);
            $white = $laptop->variants()->create(['quantity' => 1, 'name' => 'White', 'color' => 'white', 'price' => $price + 500, 'currency' => 'CZK',
                'condition' => 'new', 'stock_status' => 'in_stock', 'is_active' => true]);
            $laptop->media()->create(['product_variant_id' => $white->id, 'type' => 'image', 'disk' => 'public',
                'path' => "products/white-{$price}/1.webp", 'verification_status' => 'verified']);
        }
        foreach ([2000, 3000, 5000, 6000] as $price) {
            $this->product("Laptop for {$price}", 'laptops', null, $price, 'laptop', photo: true);
        }

        $picks = $this->get('/')->assertOk()->viewData('page')['props']['picks']['laptops'];

        $this->assertSame(['Laptop for 2000', 'Laptop for 3000', 'Laptop for 6000'], array_column($picks, 'title'));
    }

    public function test_a_customer_of_a_group_sees_their_own_price_among_the_kinds(): void
    {
        $laptop = $this->product('ThinkPad E14', 'laptops', null, 24990, 'laptop', photo: true);
        $this->product('ThinkPad X1', 'laptops', null, 30000, 'laptop', photo: true);
        $group = CustomerGroup::query()->create(['name' => 'Partners', 'is_active' => true]);
        CustomerGroupPrice::query()->create(['customer_group_id' => $group->id, 'product_variant_id' => $laptop->variants()->value('id'), 'price' => 21000]);
        $customer = Customer::query()->create(['name' => 'Partner', 'email' => 'partner@example.test', 'password' => 'secret-password', 'customer_group_id' => $group->id, 'is_active' => true]);

        $own = $this->actingAs($customer, 'customer')->get('/')->assertOk()->viewData('page')['props']['picks']['laptops'];

        $this->assertSame([[21000.0, true], [30000.0, false]], array_map(fn (array $card): array => [$card['price'], $card['own_price']], $own));
    }

    public function test_the_products_of_the_kinds_are_read_together_however_many_kinds_there_are(): void
    {
        $this->product('ThinkPad E14', 'laptops', null, 24990, 'laptop', photo: true);
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(StorefrontHome::class)->payload();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $few = $count();

        $this->partsWithKinds();
        foreach (['ssd', 'ram', 'other-tech', 'components'] as $kind) {
            foreach ([1000, 2000, 3000, 4000] as $price) {
                $this->product("{$kind} for {$price}", $kind, null, $price, 'component', photo: true);
            }
        }

        $this->assertSame($few, $count());
    }

    public function test_an_empty_catalog_gives_an_empty_start_page_not_an_error(): void
    {
        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Home')->where('screen', [])->where('arrivals', [])->where('ways', [])->where('picks', [])->where('board.kinds', [])
            ->where('stats.products', 0)->where('stats.lowest', null)->where('stats.updated_at', null)->etc());
    }

    public function test_the_catalog_with_its_filters_stays_at_its_own_address(): void
    {
        $this->get('/catalog')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Catalog/Index')->etc());
    }

    public function test_search_suggestions_are_the_catalogs_own_search_results(): void
    {
        $this->product('ThinkPad E14', 'laptops', null, 24990, 'laptop', photo: true);
        $this->product('ThinkPad X1 Carbon', 'laptops', null, 41990, 'laptop');
        $this->product('ThinkPad T14 asleep', 'laptops', null, 21990, 'laptop', active: false);
        $this->product('Zenbook 14', 'laptops', null, 31990, 'laptop');

        $response = $this->getJson('/search/suggest?q=thinkpad')->assertOk()->assertJsonPath('total', 2);
        $this->assertSame(['ThinkPad X1 Carbon', 'ThinkPad E14'], array_column($response->json('items'), 'title'));
        $this->assertSame(24990, (int) $response->json('items.1.price'));
        $this->assertStringContainsString('/products/thinkpad-e14', $response->json('items.1.url'));

        $this->getJson('/search/suggest?q=t')->assertOk()->assertExactJson(['items' => [], 'total' => 0]);
        $this->getJson('/search/suggest')->assertUnprocessable();
    }

    /** The shelf of parts with two kinds on it. */
    private function partsWithKinds(): void
    {
        $components = Category::query()->where('slug', 'components')->value('id');
        foreach (['ssd' => 31, 'ram' => 32] as $slug => $order) {
            Category::query()->updateOrCreate(['slug' => $slug], ['name' => strtoupper($slug), 'parent_id' => $components, 'sort_order' => $order, 'is_active' => true]);
        }
    }

    private function product(string $title, string $category, ?Brand $brand, ?int $price, string $type,
        string $stock = 'in_stock', bool $active = true, bool $photo = false, string $condition = 'new', string $currency = 'CZK'): Product
    {
        static $minute = 0;
        $slug = str($title)->slug()->toString();
        $product = Product::query()->create([
            'category_id' => Category::query()->where('slug', $category)->value('id'),
            'brand_id' => $brand?->id, 'title' => $title, 'slug' => $slug, 'product_type' => $type,
            'status' => 'published', 'is_active' => $active, 'published_at' => now()->addMinutes(++$minute),
        ]);
        $product->variants()->create(['quantity' => $stock === 'in_stock' ? 1 : 0, 'name' => 'Base', 'price' => $price, 'currency' => $currency, 'condition' => $condition,
            'stock_status' => $stock, 'is_default' => true, 'is_active' => true]);
        if ($photo) {
            $product->media()->create(['type' => 'image', 'disk' => 'public', 'path' => "products/{$slug}/1.webp",
                'verification_status' => 'verified']);
        }

        return $product;
    }
}
