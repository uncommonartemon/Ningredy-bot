<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AttributeDefinition;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\StorefrontHead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontHeadTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_head_words_are_the_storefronts_own(): void
    {
        $dictionary = file_get_contents(resource_path('js/i18n.js'));
        foreach (StorefrontHead::TEXTS as $locale => $texts) {
            foreach ($texts as $key => $text) {
                $this->assertStringContainsString("'{$text}'", $dictionary, "{$locale}.{$key} differs from resources/js/i18n.js");
            }
        }
        $this->assertStringContainsString("name: '".StorefrontHead::SHOP."'", file_get_contents(resource_path('js/brand.js')));
    }

    public function test_a_product_page_carries_its_name_description_photo_and_price_for_a_link_preview(): void
    {
        $product = $this->product(['title' => 'Notebook stored name', 'description' => '<p>Stored   text</p>',
            'translations' => ['cs' => ['title' => 'Notebook Alfa', 'description' => "Lehký\nnotebook <b>do práce</b>."], 'uk' => ['title' => 'Ноутбук Альфа']]]);
        // Two characteristics of the card: one in words, one a bare number with its unit.
        foreach ([['cpu', 'Processor', 'Intel Core i5', null], ['ram', 'Memory', '16', 'GB']] as [$key, $label, $value, $unit]) {
            $definition = AttributeDefinition::query()->firstOrCreate(['key' => $key], ['label' => $label, 'value_type' => 'text', 'default_unit' => $unit]);
            $product->attributes()->create(['attribute_definition_id' => $definition->id, 'value' => $value, 'normalized_value' => mb_strtolower($value)]);
        }

        $html = $this->get("/products/{$product->slug}?variant=1")->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="cs">', $html);
        $this->assertStringContainsString('<title inertia>Notebook Alfa — Ningready</title>', $html);
        // The price and the card's characteristics first, then the description in the visitor's language.
        $this->assertMatchesRegularExpression('/<meta name="description" content="1\s000\sKč · Intel Core i5 · 16 GB\. Lehký notebook do práce\.">/u', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url("/products/{$product->slug}").'">', $html);
        $this->assertStringContainsString('<meta property="og:type" content="product">', $html);
        $this->assertStringContainsString('<meta property="product:price:amount" content="1000">', $html);

        // In Ukrainian the name is translated, the description falls back to the shop's main language.
        $html = $this->withUnencryptedCookie('catalog_locale', 'uk')->get("/products/{$product->slug}")->getContent();
        $this->assertStringContainsString('<html lang="uk">', $html);
        $this->assertStringContainsString('<meta property="og:title" content="Ноутбук Альфа">', $html);
        $this->assertMatchesRegularExpression('/<meta property="og:description" content="1\s000\sCZK · Intel Core i5 · 16 GB\. Lehký notebook do práce\.">/u', $html);
    }

    public function test_a_catalog_view_names_its_category_page_and_stays_out_of_the_index(): void
    {
        $html = $this->get('/catalog?category=laptops')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/catalog').'?category=laptops">', $html);
        $this->assertStringNotContainsString('noindex', $html);

        $html = $this->get('/catalog?category=laptops&search=thinkpad&sort=price_asc')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/catalog').'?category=laptops">', $html);
        $this->assertStringContainsString('<meta name="robots" content="noindex, follow">', $html);

        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<title inertia>Repasované i nové notebooky a komponenty — Ningready</title>', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/').'">', $html);
    }

    public function test_an_address_that_leads_nowhere_shows_the_shops_own_page(): void
    {
        $gone = $this->product(['status' => 'archived']);
        foreach (['/products/no-such-product', "/products/{$gone->slug}", '/no-such-page'] as $address) {
            $this->get($address)->assertNotFound()
                ->assertInertia(fn ($page) => $page->component('Errors/NotFound', false))
                ->assertSee('<meta name="robots" content="noindex">', false);
        }
        // The page knows the version of the built storefront, so a visit from it is not refused.
        $this->assertSame(app(HandleInertiaRequests::class)->version(request()), $this->get('/products/no-such-product')->viewData('page')['version']);
        // In the visitor's language, and to a visit made by the page itself.
        $this->withUnencryptedCookie('catalog_locale', 'uk')->get('/no-such-page')->assertNotFound()->assertSee('Сторінку не знайдено — Ningready', false);
        $this->get('/no-such-page', ['X-Inertia' => 'true', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request())])
            ->assertNotFound()->assertJsonPath('component', 'Errors/NotFound');
        // The admin and the files keep the framework's own answer.
        $this->get('/admin/no-such-page')->assertNotFound()->assertDontSee('Errors/NotFound', false);
        $this->get('/build/no-such-file.js')->assertNotFound()->assertDontSee('Errors/NotFound', false);
    }

    public function test_a_product_page_asks_for_the_first_photo_of_its_gallery_with_the_page_itself(): void
    {
        $product = $this->product();
        $this->photo($product, 'second.webp', 2);
        $this->photo($product, 'first & main.webp', 1);

        $response = $this->get("/products/{$product->slug}")->assertOk();
        // The very string the main <img> of the gallery's first slide is given: another spelling of it would be a second download.
        $first = $response->viewData('page')['props']['product']['media'][0]['url'];
        $this->assertSame("/storage/products/{$product->id}/first & main.webp", $first);
        $this->assertSame([$first], $this->preloaded($response->getContent()));
        // The photo is asked for early, not ahead of the scripts that draw the page: no priority on the line.
        $this->assertStringNotContainsString('fetchpriority', $response->getContent());
    }

    public function test_the_photo_asked_for_with_the_page_is_that_of_the_offer_the_page_opens_with(): void
    {
        $product = $this->product();
        $used = $product->variants()->create(['quantity' => 1, 'fingerprint' => fake()->unique()->sha1(), 'condition' => 'used', 'price' => 700,
            'currency' => 'CZK', 'stock_status' => 'in_stock', 'is_default' => false, 'is_active' => true]);
        $this->photo($product, 'shared.webp', 1);
        $this->photo($product, 'scratch.webp', 2, $used->id);

        // The main offer, though the other is cheaper; then the one the address asks for.
        $this->assertSame(["/storage/products/{$product->id}/shared.webp"], $this->preloaded($this->get("/products/{$product->slug}")->getContent()));
        $this->assertSame(["/storage/products/{$product->id}/scratch.webp"],
            $this->preloaded($this->get("/products/{$product->slug}?variant={$used->id}")->getContent()));
    }

    public function test_a_page_with_no_photo_to_show_first_asks_for_none(): void
    {
        $bare = $this->product();
        $this->assertSame([], $this->preloaded($this->get("/products/{$bare->slug}")->assertOk()->getContent()));

        // The only photos are of another colour: the gallery is empty, and a photo it does not show is not loaded for nothing.
        $product = $this->product();
        $product->variants()->first()->update(['color' => 'Black']);
        $silver = $product->variants()->create(['quantity' => 1, 'fingerprint' => fake()->unique()->sha1(), 'condition' => 'new', 'price' => 1100,
            'color' => 'Silver', 'currency' => 'CZK', 'stock_status' => 'in_stock', 'is_default' => false, 'is_active' => true]);
        $this->photo($product, 'silver.webp', 1, $silver->id);
        $this->assertSame([], $this->preloaded($this->get("/products/{$product->slug}")->assertOk()->getContent()));

        // Home, the catalog with that product's card in it, and the cart have no main photo.
        foreach (['/', '/catalog', '/cart'] as $address) {
            $this->assertSame([], $this->preloaded($this->get($address)->assertOk()->getContent()), $address);
        }
    }

    /** @return list<string> the addresses of the pictures the page's head asks for ahead */
    private function preloaded(string $html): array
    {
        preg_match_all('/<link rel="preload" as="image" href="([^"]*)"/', $html, $links);

        return array_map(html_entity_decode(...), $links[1]);
    }

    private function photo(Product $product, string $name, int $order, ?int $variant = null): void
    {
        $product->media()->create(['product_variant_id' => $variant, 'type' => 'image', 'disk' => 'public', 'path' => "products/{$product->id}/{$name}",
            'sort_order' => $order, 'is_primary' => $order === 1, 'verification_status' => 'manual']);
    }

    private function product(array $attributes = []): Product
    {
        $category = Category::where('slug', 'laptops')->firstOrFail();
        $brand = Brand::query()->firstOrCreate(['slug' => 'head-brand'], ['name' => 'Head brand']);
        $product = Product::query()->create([
            'category_id' => $category->id, 'brand_id' => $brand->id, 'canonical_key' => fake()->unique()->slug(),
            'product_type' => 'laptop', 'status' => 'published', 'slug' => fake()->unique()->slug(), 'title' => 'Head test laptop',
            'is_active' => true, 'published_at' => now(), ...$attributes,
        ]);
        $product->variants()->create(['quantity' => 1, 'fingerprint' => fake()->unique()->sha1(), 'condition' => 'new', 'price' => 1000, 'currency' => 'CZK',
            'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true]);

        return $product->refresh();
    }
}
