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
        $this->product('ThinkPad E14', 'laptops', $lenovo, 24990, 'laptop', photo: true);
        $this->product('Zenbook 14', 'laptops', $asus, 31990, 'laptop', stock: 'preorder');
        // Sold out: not on the site until units come (decision of 2026-12-23).
        $this->product('Sold-out laptop', 'laptops', $lenovo, 1990, 'laptop', stock: 'out_of_stock', photo: true);
        $this->product('Samsung 990 Pro', 'components', null, 3490, 'component', photo: true);
        // Taken off sale: it sleeps, so the start page does not count or show it.
        $this->product('Sleeping laptop', 'laptops', $lenovo, 990, 'laptop', active: false, photo: true);

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Home')
            // Nothing is laid onto the drawn laptop any more (decision of 2026-12-24).
            ->missing('screen')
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

        $this->assertSame(['not_new', 'new', 'parts'], array_column($ways, 'key'));
        $this->assertSame([3, 2, 2], array_column($ways, 'count'));
        $this->assertSame([['price' => 1290.0, 'currency' => 'CZK'], ['price' => 890.0, 'currency' => 'CZK'], ['price' => 890.0, 'currency' => 'CZK']],
            array_column($ways, 'lowest'));
        // Not new is every condition but new that the catalog actually holds; the most numerous names the way.
        parse_str(parse_url($ways[0]['href'], PHP_URL_QUERY), $notNew);
        $this->assertSame(['condition' => ['used', 'refurbished']], $notNew);
        $this->assertSame([['used', 'refurbished'], ['new'], []], array_column($ways, 'conditions'));
        // Each link opens exactly the products its way counted.
        foreach ($ways as $way) {
            $this->get($way['href'])->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('Catalog/Index')->where('products.total', $way['count'])->etc());
        }
    }

    public function test_the_page_is_given_the_conditions_its_offers_are_in_and_no_others(): void
    {
        // Made in another order than the catalog's own.
        $this->product('Used one', 'laptops', null, 5490, 'laptop', condition: 'used');
        $this->product('Used two', 'laptops', null, 5490, 'laptop', condition: 'used');
        $this->product('Opened', 'laptops', null, 5490, 'laptop', condition: 'open_box');
        $several = $this->product('New, and used too', 'laptops', null, 18990, 'laptop');
        foreach ([8000, 9000] as $price) {
            $several->variants()->create(['quantity' => 1, 'name' => "Used for {$price}", 'price' => $price, 'currency' => 'CZK', 'condition' => 'used', 'stock_status' => 'in_stock', 'is_active' => true]);
        }
        // None of these is on the site: asleep, sold out, without a price, a sold-out offer beside one on sale.
        $this->product('Sleeping restored', 'laptops', null, 990, 'laptop', active: false, condition: 'refurbished');
        $this->product('Sold-out restored', 'laptops', null, 990, 'laptop', stock: 'out_of_stock', condition: 'refurbished');
        $this->product('Unpriced restored', 'laptops', null, null, 'laptop', condition: 'refurbished');
        $several->variants()->create(['quantity' => 0, 'name' => 'Restored', 'price' => 7000, 'currency' => 'CZK', 'condition' => 'refurbished', 'stock_status' => 'out_of_stock', 'is_active' => true]);

        $conditions = $this->get('/')->assertOk()->viewData('page')['props']['conditions'];

        $this->assertSame([['key' => 'new', 'count' => 1], ['key' => 'open_box', 'count' => 1], ['key' => 'used', 'count' => 3]], $conditions);
        foreach ($conditions as $condition) {
            $this->get('/catalog?condition[]='.$condition['key'])->assertInertia(fn (Assert $page) => $page->where('products.total', $condition['count'])->etc());
        }
        // The word returns with the goods.
        $this->product('Restored', 'laptops', null, 6990, 'laptop', condition: 'refurbished');
        $this->assertSame(['new', 'open_box', 'used', 'refurbished'], array_column($this->get('/')->viewData('page')['props']['conditions'], 'key'));
    }

    public function test_the_way_to_what_is_not_new_is_named_after_its_most_numerous_condition(): void
    {
        $named = fn (): array => $this->get('/')->viewData('page')['props']['ways'][0]['conditions'];
        $this->product('Opened', 'laptops', null, 5490, 'laptop', condition: 'open_box');
        $this->product('Used', 'laptops', null, 5490, 'laptop', condition: 'used');
        // Equal numbers stand in the catalog's order.
        $this->assertSame(['open_box', 'used'], $named());
        $this->product('Used two', 'laptops', null, 5490, 'laptop', condition: 'used');
        $this->assertSame(['used', 'open_box'], $named());
        $this->product('Restored one', 'laptops', null, 5490, 'laptop', condition: 'refurbished');
        $this->product('Restored two', 'laptops', null, 5490, 'laptop', condition: 'refurbished');
        $this->product('Restored three', 'laptops', null, 5490, 'laptop', condition: 'refurbished');
        $this->assertSame(['refurbished', 'used', 'open_box'], $named());
    }

    public function test_the_way_to_the_parts_counts_what_the_tile_of_their_shelf_counts(): void
    {
        $this->partsWithKinds();
        // A shop types its monitors as parts and gives them a shelf of their own.
        Category::query()->create(['name' => 'Monitors', 'slug' => 'monitors', 'product_type_affinity' => 'component', 'sort_order' => 90, 'is_active' => true]);
        $this->product('Drive', 'ssd', null, 990, 'component');
        $this->product('Module', 'ram', null, 890, 'component');
        $this->product('Monitor', 'monitors', null, 90, 'component');
        $way = function (): array {
            $props = $this->get('/')->assertOk()->viewData('page')['props'];
            $way = collect($props['ways'])->firstWhere('key', 'parts');
            $this->get($way['href'])->assertInertia(fn (Assert $page) => $page->where('products.total', $way['count'])->etc());

            return [$way, collect($props['board']['kinds'])->keyBy('slug')];
        };

        [$parts, $kinds] = $way();
        $this->assertSame('/catalog?category=components', $parts['href']);
        $this->assertSame([2, 2], [$parts['count'], $kinds['components']['count']]);
        $this->assertEquals([890, 890], [$parts['lowest']['price'], $kinds['components']['lowest']['price']]);

        // Kinds without a shelf over them have no tile for parts: the way is the type itself.
        Category::query()->whereIn('slug', ['ssd', 'ram'])->update(['parent_id' => null, 'product_type_affinity' => 'component']);
        [$parts] = $way();
        $this->assertSame(['/catalog?types%5B0%5D=component', 3], [$parts['href'], $parts['count']]);
    }

    public function test_the_page_is_told_which_goods_the_catalog_holds_and_which_stand_behind_each_way(): void
    {
        $this->partsWithKinds();
        Category::query()->create(['name' => 'Monitors', 'slug' => 'monitors-2', 'product_type_affinity' => 'component', 'sort_order' => 90, 'is_active' => true]);
        $told = function (): array {
            $props = $this->get('/')->assertOk()->viewData('page')['props'];

            return [$props['goods'], array_column($props['ways'], 'goods', 'key')];
        };

        // A shop types its monitors as parts: they are neither named so nor a way to the parts.
        $this->product('Monitor', 'monitors-2', null, 3990, 'component');
        $this->assertSame([['other'], ['new' => ['other']]], $told());
        $this->product('Module', 'ram', null, 890, 'component', condition: 'used');
        $this->product('Drive', 'ssd', null, 990, 'component', active: false);
        $this->assertSame([['component', 'other'], ['not_new' => [], 'new' => ['other'], 'parts' => ['ram']]], $told());
        $this->product('Drive on sale', 'ssd', null, 990, 'component');
        $this->product('Laptop', 'laptops', null, 9990, 'laptop', condition: 'used');
        $this->assertSame([['laptop', 'component', 'other'], ['not_new' => [], 'new' => ['component', 'other'], 'parts' => ['ssd', 'ram']]], $told());
    }

    public function test_a_way_with_nothing_in_it_is_left_out(): void
    {
        $this->product('ThinkPad E14 Gen 5', 'laptops', null, 18990, 'laptop', photo: true);
        $this->product('ThinkPad X1', 'laptops', null, 24990, 'laptop');

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('ways', [['key' => 'new', 'count' => 2, 'lowest' => ['price' => 18990, 'currency' => 'CZK'], 'conditions' => ['new'], 'goods' => ['laptop'], 'href' => '/catalog?condition%5B0%5D=new']])
            ->etc());
    }

    public function test_products_without_a_price_give_the_start_page_nothing_to_show(): void
    {
        // Neither nothing nor zero is a price, and a product without one is not on the site (decision of 2026-12-19):
        // the start page knows none of them, so it shows no product and no price it cannot open.
        $this->product('ThinkPad E14 Gen 5', 'laptops', null, null, 'laptop', photo: true);
        $this->product('ThinkPad X1', 'laptops', null, 0, 'laptop', photo: true);

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('arrivals', [])->where('conditions', [])->where('ways', [])->where('picks', [])->where('board.kinds', [])
            ->where('stats.products', 0)->where('stats.lowest', null)
            ->etc());
    }

    public function test_the_whole_catalog_shows_no_product_without_a_price(): void
    {
        $older = $this->product('ThinkPad E14', 'laptops', null, 24990, 'laptop', photo: true);
        $part = $this->product('Samsung 990 Pro', 'components', null, 3490, 'component', photo: true);
        // The newest laptop has no price yet: the site does not show it (decision of 2026-12-19).
        $unpriced = $this->product('Latitude without a price', 'laptops', null, null, 'laptop', photo: true);

        $this->assertSame([$part->id, $older->id], $this->windowOfTheWholeCatalog());

        // The price of a product may stand on a configuration that is not its first one: the window shows that one.
        $second = $this->product('Vivobook priced by its second configuration', 'laptops', null, null, 'laptop', photo: true);
        $priced = $second->variants()->create(['quantity' => 1, 'name' => '16 GB', 'price' => 15990, 'currency' => 'CZK', 'condition' => 'new',
            'stock_status' => 'in_stock', 'is_active' => true]);

        $this->assertSame([$second->id, $part->id, $older->id], $this->windowOfTheWholeCatalog());
        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('arrivals.0.price', 15990)
            ->where('arrivals.0.url', "/products/{$second->slug}?variant={$priced->id}")
            ->etc());

        // Chosen by the shop, it is still skipped while it has no price, as one without a photo is; priced, it leads.
        StorefrontShowcase::save([$unpriced->id]);
        $this->assertSame([$second->id, $part->id, $older->id], $this->windowOfTheWholeCatalog());
        $unpriced->variants()->update(['price' => 21990]);
        $this->assertSame([$unpriced->id, $second->id, $part->id], $this->windowOfTheWholeCatalog());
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

    public function test_the_first_screen_shows_the_shops_showcase_for_the_whole_catalog(): void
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

        // Chosen first, in the shop's order, whatever is newer; then the newest; nothing twice.
        $this->assertSame([$part->id, $first->id, $newest[3]->id], $this->windowOfTheWholeCatalog());
        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            // The rest of the list follows; one without a photo comes last, chosen or not.
            ->where('arrivals', fn ($arrivals) => collect($arrivals)->pluck('id')->all()
                === [$part->id, $first->id, $newest[3]->id, $newest[2]->id, $newest[1]->id, $photoless->id])
            ->etc());

        // Three of its own fill the window, and another order of theirs is the order shown.
        StorefrontShowcase::save([$newest[1]->id, $photoless->id, $part->id, $first->id, $newest[2]->id]);
        $this->assertSame([$newest[1]->id, $part->id, $first->id], $this->windowOfTheWholeCatalog());
    }

    public function test_the_whole_catalog_shows_products_with_photos_however_many_newer_ones_have_none(): void
    {
        $pictured = array_map(fn (int $number): int => $this->product("Laptop with a photo {$number}", 'laptops', null, 10000 + $number, 'laptop', photo: true)->id, [1, 2, 3]);
        foreach (range(1, 14) as $number) {
            $this->product("Newer without a photo {$number}", 'laptops', null, 20000 + $number, 'laptop');
        }

        $this->assertSame(array_reverse($pictured), $this->windowOfTheWholeCatalog());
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
        $this->assertSame(['id', 'url', 'title', 'translations', 'condition', 'brand', 'price', 'own_price', 'price_from', 'currency', 'stock_status', 'image', 'image_set'],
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
        // Each carries the condition of the offer whose price it shows.
        $this->assertSame(['used', 'new', 'new'], array_column($picks, 'condition'));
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
            ->component('Home')->where('arrivals', [])->where('ways', [])->where('picks', [])->where('board.kinds', [])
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

    /**
     * The products the first screen shows for its tile «the whole catalog»: of what the page is given, the first three with
     * a photo (`FirstScreen.vue`).
     *
     * @return list<int>
     */
    private function windowOfTheWholeCatalog(): array
    {
        $arrivals = $this->get('/')->assertOk()->viewData('page')['props']['arrivals'];

        return collect($arrivals)->filter(fn (array $card): bool => filled($card['image']))->take(3)->pluck('id')->values()->all();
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
