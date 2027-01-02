<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupPrice;
use App\Models\Product;
use App\Services\Catalog\ShopContacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Decision of 2026-12-11: what the shop tells a search engine that asks before it reads - the
 * list of its pages, where not to go, and on a page the facts schema.org names.
 */
class StorefrontSearchEnginesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sitemap_lists_the_pages_the_storefront_leads_to_and_nothing_off_sale(): void
    {
        $laptops = Category::where('slug', 'laptops')->firstOrFail();
        $gaming = Category::query()->create(['name' => 'Gaming', 'slug' => 'gaming-laptops', 'parent_id' => $laptops->id, 'is_active' => true, 'sort_order' => 11]);
        Category::query()->create(['name' => 'Hidden', 'slug' => 'hidden-kind', 'parent_id' => $laptops->id, 'is_active' => false, 'sort_order' => 12]);
        $shown = $this->product(['slug' => 'shown-laptop', 'category_id' => $gaming->id]);
        $this->product(['slug' => 'archived-laptop', 'status' => 'archived']);
        $this->product(['slug' => 'sleeping-laptop', 'is_active' => false]);
        // The page changed when its configuration did: a new price is a change of the page.
        Product::query()->whereKey($shown->id)->update(['updated_at' => '2026-12-01 10:00:00']);
        $shown->variants()->update(['updated_at' => '2026-12-03 12:30:00']);

        $response = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        // Asking for the list starts no session.
        $this->assertSame([], $response->headers->getCookies());
        $pages = $this->pages($response->getContent());

        $changed = '2026-12-03T12:30:00'.now()->format('P');
        $this->assertSame([
            url('/') => $changed,
            url('/catalog') => $changed,
            // A category holds the products of the kinds under it; one without products is not a page to find.
            url('/catalog').'?category=laptops' => $changed,
            url('/catalog').'?category=gaming-laptops' => $changed,
            url('/products/shown-laptop') => $changed,
        ], $pages);
    }

    public function test_an_empty_shop_still_names_its_start_page_and_catalog(): void
    {
        // Nothing has changed where there is nothing: the two pages come without a date.
        $this->assertSame([url('/') => '', url('/catalog') => ''], $this->pages($this->get('/sitemap.xml')->assertOk()->getContent()));
    }

    public function test_robots_names_the_sitemap_and_keeps_the_admin_and_accounts_out(): void
    {
        $response = $this->get('/robots.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $this->assertSame([], $response->headers->getCookies());
        $lines = explode("\n", trim($response->getContent()));

        $this->assertSame('User-agent: *', $lines[0]);
        $this->assertContains('Disallow: /admin', $lines);
        $this->assertContains('Disallow: /account', $lines);
        $this->assertContains('Sitemap: '.url('/sitemap.xml'), $lines);
        // The storefront, its photos and its built files stay open: a page is read by running it.
        $this->assertSame([], array_values(array_filter($lines, fn (string $line): bool => in_array($line, ['Disallow: /', 'Disallow: /catalog', 'Disallow: /products', 'Disallow: /storage', 'Disallow: /build'], true))));
        // The file is the application's: a file of that name in public/ would be served in its place,
        // and the web server hands the address on to the application.
        $this->assertFileDoesNotExist(public_path('robots.txt'));
        $this->assertMatchesRegularExpression('/location = \/robots\.txt\s*\{[^}]*try_files \$uri \/index\.php\?\$query_string;/', file_get_contents(base_path('deploy/nginx/ningredy.conf')));
    }

    public function test_a_product_page_states_its_facts_and_one_offer(): void
    {
        $product = $this->product(['title' => 'Stored name', 'model' => 'Alfa 14', 'description' => 'Stored English text',
            'translations' => ['cs' => ['title' => 'Notebook Alfa 14', 'description' => "Lehký\nnotebook <b>do práce</b>."]]],
            ['condition' => 'refurbished', 'price' => 12990, 'sku' => 'SKU-1', 'mpn' => 'MPN-1', 'gtin' => '8590000000017']);
        $product->media()->create(['type' => 'image', 'role' => 'gallery', 'disk' => 'public', 'path' => 'products/alfa.jpg', 'is_primary' => true, 'verification_status' => 'manual']);

        [$facts, $trail] = $this->schemas("/products/{$product->slug}");

        $this->assertSame('https://schema.org', $facts['@context']);
        $this->assertSame('Product', $facts['@type']);
        $this->assertSame('Notebook Alfa 14', $facts['name']);
        $this->assertSame('Lehký notebook do práce.', $facts['description']);
        $this->assertSame(url("/products/{$product->slug}"), $facts['url']);
        $this->assertSame([url('/storage/products/alfa.jpg')], $facts['image']);
        $this->assertSame(['@type' => 'Brand', 'name' => 'Head brand'], $facts['brand']);
        $this->assertSame('Alfa 14', $facts['model']);
        $this->assertSame('Notebooky', $facts['category']);
        $this->assertSame(['SKU-1', 'MPN-1', '8590000000017'], [$facts['sku'], $facts['mpn'], $facts['gtin']]);
        $this->assertSame([
            '@type' => 'Offer',
            'url' => url("/products/{$product->slug}"),
            'price' => 12990,
            'priceCurrency' => 'CZK',
            'availability' => 'https://schema.org/InStock',
            'itemCondition' => 'https://schema.org/RefurbishedCondition',
        ], $facts['offers']);

        $this->assertSame('BreadcrumbList', $trail['@type']);
        $this->assertSame([
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Katalog elektroniky', 'item' => url('/catalog')],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Notebooky', 'item' => url('/catalog').'?category=laptops'],
            ['@type' => 'ListItem', 'position' => 3, 'name' => 'Notebook Alfa 14'],
        ], $trail['itemListElement']);
    }

    public function test_several_offers_are_stated_from_the_lowest_price_to_the_highest(): void
    {
        $product = $this->product([], ['price' => 15000.5, 'sku' => 'SKU-A']);
        $second = $product->variants()->create(['fingerprint' => fake()->unique()->sha1(), 'name' => '32 GB', 'condition' => 'used', 'price' => 9000,
            'currency' => 'CZK', 'stock_status' => 'preorder', 'is_active' => true, 'sku' => 'SKU-B']);
        // A configuration without a price, at zero or switched off is no offer.
        foreach ([['price' => null], ['price' => 0], ['price' => 100, 'is_active' => false]] as $other) {
            $product->variants()->create(['quantity' => ($other['stock_status'] ?? 'in_stock') === 'in_stock' ? 1 : 0, 'fingerprint' => fake()->unique()->sha1(), 'condition' => 'new', 'currency' => 'CZK', 'stock_status' => 'in_stock', 'is_active' => true, ...$other]);
        }

        // The prices are those the page shows: whole units.
        $offers = $this->schemas("/products/{$product->slug}")[0]['offers'];

        $this->assertSame(['AggregateOffer', 9000, 15001, 'CZK', 2], [$offers['@type'], $offers['lowPrice'], $offers['highPrice'], $offers['priceCurrency'], $offers['offerCount']]);
        $this->assertSame([
            '@type' => 'Offer',
            'url' => url("/products/{$product->slug}").'?variant='.$second->id,
            'price' => 9000,
            'priceCurrency' => 'CZK',
            'availability' => 'https://schema.org/PreOrder',
            'itemCondition' => 'https://schema.org/UsedCondition',
            'sku' => 'SKU-B',
        ], collect($offers['offers'])->firstWhere('sku', 'SKU-B'));
        // The codes are a configuration's: with several on sale the product itself names none.
        $this->assertArrayNotHasKey('sku', $this->schemas("/products/{$product->slug}")[0]);

        // Prices in two currencies have no lowest: the offers stand side by side.
        $second->update(['currency' => 'EUR']);
        $offers = $this->schemas("/products/{$product->slug}")[0]['offers'];
        $this->assertSame(['Offer', 'Offer'], array_column($offers, '@type'));
        $this->assertEqualsCanonicalizing(['CZK', 'EUR'], array_column($offers, 'priceCurrency'));
    }

    public function test_the_facts_state_what_a_buyer_is_offered(): void
    {
        $product = $this->product([], ['price' => 15000, 'sku' => 'SKU-A']);
        $sold = $product->variants()->create(['fingerprint' => fake()->unique()->sha1(), 'name' => '32 GB', 'condition' => 'used', 'price' => 9000,
            'currency' => 'CZK', 'stock_status' => 'out_of_stock', 'is_active' => true, 'sku' => 'SKU-B']);

        // A sold-out configuration beside one on sale is not offered on the page (decision of 2026-12-14), so not here either.
        $facts = $this->schemas("/products/{$product->slug}")[0];
        $this->assertSame(['Offer', 15000, 'https://schema.org/InStock'], [$facts['offers']['@type'], $facts['offers']['price'], $facts['offers']['availability']]);
        $this->assertSame(url("/products/{$product->slug}"), $facts['offers']['url']);
        $this->assertSame('SKU-A', $facts['sku']);

        // Everything sold out and the product shown on purpose (decision of 2026-12-23): the page shows the main
        // configuration as out of stock, and so do the facts - whatever word was kept about it.
        $product->variants()->where('id', '!=', $sold->id)->update(['quantity' => 0, 'stock_status' => 'in_stock']);
        $this->assertSame([], $this->schemas("/products/{$product->slug}", 404));
        $product->update(['show_sold_out' => true]);
        $facts = $this->schemas("/products/{$product->slug}")[0];
        $this->assertSame(['Offer', 15000, 'https://schema.org/OutOfStock'], [$facts['offers']['@type'], $facts['offers']['price'], $facts['offers']['availability']]);
    }

    public function test_a_product_without_a_price_has_no_page_to_state_and_a_groups_price_is_never_stated(): void
    {
        // Not shown on the site (decision of 2026-12-19): there is no page to state facts on, nor a line in the sitemap.
        $unpriced = $this->product([], ['price' => null]);
        $this->assertSame([], $this->schemas("/products/{$unpriced->slug}", 404));
        $this->assertArrayNotHasKey(url("/products/{$unpriced->slug}"), $this->pages($this->get('/sitemap.xml')->assertOk()->getContent()));

        $priced = $this->product([], ['price' => 1000]);
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        $customer = Customer::query()->create(['customer_group_id' => $group->id, 'name' => 'Partner', 'email' => 'partner@example.test', 'password' => 'partner-password']);
        CustomerGroupPrice::query()->create(['customer_group_id' => $group->id, 'product_variant_id' => $priced->variants->first()->id, 'price' => 800]);
        $this->actingAs($customer, 'customer');
        $this->app->forgetScopedInstances();

        $this->assertSame(1000, $this->schemas("/products/{$priced->slug}")[0]['offers']['price']);
    }

    public function test_the_start_page_says_whose_site_it_is_and_a_category_page_the_way_to_it(): void
    {
        [$site, $shop] = $this->schemas('/')[0]['@graph'];
        $this->assertSame(['WebSite', 'Ningready', url('/'), 'cs'], [$site['@type'], $site['name'], $site['url'], $site['inLanguage']]);
        $this->assertSame($shop['@id'], $site['publisher']['@id']);
        // Nothing is stated that the shop's contacts do not hold.
        $this->assertSame(['@type' => 'OnlineStore', '@id' => url('/').'/#shop', 'name' => 'Ningready', 'url' => url('/'), 'logo' => url('/apple-touch-icon.png')], $shop);

        ShopContacts::save(['phone' => '+420 111 222 333', 'email' => 'shop@example.test', 'telegram' => 'example_shop', 'address' => 'Hlavní 1, Praha', 'legal_name' => 'Example s.r.o.', 'vat_id' => 'CZ12345678']);
        $shop = $this->schemas('/')[0]['@graph'][1];
        $this->assertSame(['Example s.r.o.', 'CZ12345678', '+420 111 222 333', 'shop@example.test', 'Hlavní 1, Praha', ['https://t.me/example_shop']],
            [$shop['legalName'], $shop['vatID'], $shop['telephone'], $shop['email'], $shop['address'], $shop['sameAs']]);

        $laptops = Category::where('slug', 'laptops')->firstOrFail();
        $gaming = Category::query()->create(['name' => 'Gaming', 'slug' => 'gaming-laptops', 'parent_id' => $laptops->id, 'is_active' => true, 'sort_order' => 11]);
        $gaming->translations()->create(['locale' => 'cs', 'name' => 'Herní notebooky']);
        $this->assertSame(['Katalog elektroniky', 'Notebooky', 'Herní notebooky'], array_column($this->schemas('/catalog?category=gaming-laptops')[0]['itemListElement'], 'name'));
        // The catalog itself is the first step of every way: it has none to state. Nor has a page that is not there.
        $this->assertSame([], $this->schemas('/catalog'));
        $this->assertSame([], $this->schemas('/no-such-page', 404));
    }

    public function test_a_name_cannot_close_the_block_it_is_written_in(): void
    {
        $product = $this->product(['title' => 'Laptop </script><script>alert(1)</script> & co']);

        $html = $this->get("/products/{$product->slug}")->assertOk()->getContent();

        $this->assertStringNotContainsString('</script><script>alert(1)', $html);
        $this->assertSame('Laptop </script><script>alert(1)</script> & co', $this->schemas("/products/{$product->slug}")[0]['name']);
    }

    /** @return array<string, string> address => the moment it last changed, as the list is read by its protocol */
    private function pages(string $xml): array
    {
        $list = simplexml_load_string($xml);
        $this->assertSame('http://www.sitemaps.org/schemas/sitemap/0.9', $list->getNamespaces()['']);
        $pages = [];
        foreach ($list->url as $page) {
            $pages[(string) $page->loc] = (string) $page->lastmod;
        }

        return $pages;
    }

    /** @return list<array<string, mixed>> the facts a page states, as a search engine reads them */
    private function schemas(string $address, int $status = 200): array
    {
        $html = $this->get($address)->assertStatus($status)->getContent();
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $blocks);

        return array_map(function (string $block): array {
            $facts = json_decode($block, true);
            $this->assertIsArray($facts, 'The block is not JSON: '.$block);

            return $facts;
        }, $blocks[1]);
    }

    private function product(array $attributes = [], array $variant = []): Product
    {
        $brand = Brand::query()->firstOrCreate(['slug' => 'head-brand'], ['name' => 'Head brand']);
        $product = Product::query()->create([
            'category_id' => Category::where('slug', 'laptops')->value('id'), 'brand_id' => $brand->id, 'canonical_key' => fake()->unique()->slug(),
            'product_type' => 'laptop', 'status' => 'published', 'slug' => fake()->unique()->slug(), 'title' => 'Search test laptop',
            'is_active' => true, 'published_at' => now(), ...$attributes,
        ]);
        $product->variants()->create(['quantity' => ($variant['stock_status'] ?? 'in_stock') === 'in_stock' ? 1 : 0, 'fingerprint' => fake()->unique()->sha1(), 'condition' => 'new', 'price' => 1000, 'currency' => 'CZK',
            'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true, ...$variant]);

        return $product->refresh();
    }
}
