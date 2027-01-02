<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AttributeDefinition;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\StorefrontHead;
use App\Services\Products\CatalogLocales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Tests\TestCase;

class StorefrontHeadTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_head_words_are_the_storefronts_own(): void
    {
        $dictionary = file_get_contents(resource_path('js/i18n.js'));
        foreach (StorefrontHead::TEXTS as $locale => $texts) {
            foreach (Arr::dot($texts) as $key => $text) {
                $this->assertStringContainsString("'{$text}'", $dictionary, "{$locale}.{$key} differs from resources/js/i18n.js");
            }
        }
        $this->assertStringContainsString("name: '".StorefrontHead::SHOP."'", file_get_contents(resource_path('js/brand.js')));
    }

    public function test_the_head_builds_its_sentences_as_the_page_does(): void
    {
        // The same examples as tests/Node/home-words.test.mjs reads.
        $examples = json_decode((string) file_get_contents(base_path('tests/Node/fixtures/home-words.json')), true);
        CatalogLocales::save(['cs', 'uk'], ['cs', 'uk', 'en'], 'cs');
        foreach ($examples['sentences'] as $example) {
            $request = Request::create('/', cookies: ['catalog_locale' => $example['locale']]);
            $head = app(StorefrontHead::class)->home($request, $example['goods'], $this->named($example['words']), array_map(fn (string $key): array => ['key' => $key, 'count' => 1], $example['conditions']));
            $this->assertSame($example['title'], $head['heading']);
            // A description is one line of plain spaces.
            $this->assertStringEndsWith($this->plain(trim($example['line'].' '.StorefrontHead::TEXTS[$example['locale']]['everyOffer'])), $head['description']);
        }
        foreach ($examples['counts'] as $locale => $counts) {
            foreach ($counts as $count => $words) {
                $this->assertSame($words, StorefrontHead::productCount((int) $count, $locale));
            }
        }
    }

    public function test_the_start_page_tells_what_the_shop_sells_and_in_which_conditions(): void
    {
        $this->kinds();
        foreach ([['ram', 'new'], ['ram', 'open_box'], ['ram', 'used'], ['ssd', 'new'], ['ssd', 'used'], ['laptops', 'new']] as [$slug, $condition]) {
            $this->product(['category_id' => Category::query()->where('slug', $slug)->value('id'), 'product_type' => $slug === 'laptops' ? 'laptop' : 'component'])->variants()->update(['condition' => $condition]);
        }
        // Off the site, so its condition is not named.
        $this->product(['is_active' => false])->variants()->update(['condition' => 'refurbished']);

        $this->get('/')->assertOk()
            ->assertSee('<title inertia>Paměti, SSD a notebooky: nové i použité — Ningready</title>', false)
            // The largest part first, the laptops last; the shelf over the kinds does not name their goods again.
            ->assertSee('<meta name="description" content="Paměti RAM, SSD a notebooky. Nové, rozbalené i použité. U každé nabídky vidíte stav, cenu a dostupnost.">', false);
        $this->withUnencryptedCookie('catalog_locale', 'uk')->get('/')->assertOk()
            ->assertSee('<title inertia>Пам’ять, SSD і ноутбуки: нові та вживані — Ningready</title>', false)
            ->assertSee('<meta name="description" content="Оперативна пам’ять, SSD і ноутбуки. Нові, з відкритої упаковки та вживані. Біля кожного товару – стан, ціна й наявність.">', false);
    }

    public function test_a_description_names_a_kind_fewer_rather_than_end_in_the_middle_of_a_sentence(): void
    {
        $kinds = collect(range(1, 5))->map(fn (int $number): array => ['category' => (new Category(['name' => str_repeat('K', 30).$number, 'slug' => "k{$number}"]))->setRelation('translations', collect()), 'word' => null]);

        $description = app(StorefrontHead::class)->home(Request::create('/'), ['laptop'], $kinds, [['key' => 'new', 'count' => 1]])['description'];

        $this->assertLessThanOrEqual(StorefrontHead::DESCRIPTION_LENGTH, mb_strlen($description));
        $this->assertStringContainsString('K3. Nové. ', $description);
        $this->assertStringEndsWith($this->plain(StorefrontHead::TEXTS['cs']['everyOffer']), $description);
    }

    public function test_a_kind_named_within_the_sentence_keeps_the_capitals_that_are_its_own(): void
    {
        $kinds = collect(['Notebooky', 'Mobilní telefony', 'iPhone', 'SSD disky', 'Samsung hodinky', 'Žárovky'])
            ->map(fn (string $name): array => ['category' => (new Category(['name' => $name, 'slug' => $name]))->setRelation('translations', collect()), 'word' => null]);

        $description = app(StorefrontHead::class)->home(Request::create('/'), ['other'], $kinds, [], ['Samsung'])['description'];

        $this->assertStringStartsWith('Notebooky, mobilní telefony, iPhone, SSD disky, Samsung hodinky a žárovky. ', $description);
    }

    public function test_a_category_page_describes_what_it_holds_itself(): void
    {
        $this->kinds();
        $ram = Category::query()->where('slug', 'ram')->value('id');
        $this->product(['category_id' => $ram])->variants()->update(['condition' => 'used', 'price' => 390]);
        $this->product(['category_id' => $ram]);
        $this->product()->variants()->update(['condition' => 'open_box', 'price' => 100]);
        $description = function (string $address): string {
            preg_match('/<meta name="description" content="([^"]*)">/', $this->get($address)->assertOk()->getContent(), $found);

            return $this->plain(html_entity_decode($found[1] ?? ''));
        };

        $this->assertSame('Operační paměť: 2 produkty, ceny od 390 Kč. Nové i použité. U každé nabídky vidíte stav, cenu a dostupnost.', $description('/catalog?category=ram'));
        // The shelf counts the kinds on it.
        $this->assertStringStartsWith('Komponenty: 2 produkty, ceny od 390 Kč.', $description('/catalog?category=components'));
        $this->assertStringStartsWith('Katalog elektroniky: 3 produkty, ceny od 100 Kč. Nové, rozbalené i použité.', $description('/catalog'));
        // A category with nothing on the site has nothing to say of itself.
        $this->assertSame('', $description('/catalog?category=computers'));
    }

    private function plain(string $text): string
    {
        return preg_replace('/\h/u', ' ', $text);
    }

    /**
     * Kinds the page has words of its own for.
     *
     * @param  list<string>  $words
     * @return Collection<int, array{category: Category, word: string}>
     */
    private function named(array $words): Collection
    {
        return collect($words)->map(fn (string $word): array => ['category' => new Category(['name' => $word, 'slug' => $word]), 'word' => $word]);
    }

    /** Two kinds on the shelf of components, named as the shop names them. */
    private function kinds(): void
    {
        $shelf = Category::query()->where('slug', 'components')->value('id');
        foreach (['ram' => ['cs' => 'Operační paměť', 'uk' => 'Оперативна пам’ять'], 'ssd' => ['cs' => 'SSD disky', 'uk' => 'SSD-накопичувачі']] as $slug => $names) {
            $kind = Category::query()->updateOrCreate(['slug' => $slug], ['name' => strtoupper($slug), 'parent_id' => $shelf, 'sort_order' => 31, 'is_active' => true]);
            foreach ($names as $locale => $name) {
                $kind->translations()->updateOrCreate(['locale' => $locale], ['name' => $name]);
            }
        }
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

    /** One price in everything a page says of an offer: what it shows, its description, the link's preview and the structured data. */
    public function test_a_stored_fraction_is_the_shown_price_everywhere_in_the_head(): void
    {
        $product = $this->product();
        $main = $product->variants()->firstOrFail();
        $schema = function () use ($product): array {
            $html = $this->get("/products/{$product->slug}")->assertOk()->getContent();
            preg_match('/<meta property="product:price:amount" content="([^"]*)">/', $html, $preview);
            preg_match('/<meta name="description" content="([\d\s]+) Kč/u', $html, $said);
            preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $blocks);
            $offers = collect($blocks[1])->map(fn (string $block): array => json_decode($block, true))->firstWhere('@type', 'Product')['offers'];

            return [$preview[1], preg_replace('/\D/u', '', $said[1]), $offers];
        };
        foreach ([[999.4, 999], [999.5, 1000], [1000.5, 1001]] as [$stored, $read]) {
            $main->update(['price' => $stored]);
            [$preview, $said, $offers] = $schema();
            $this->assertSame([(string) $read, (string) $read, $read], [$preview, $said, $offers['price']], (string) $stored);
        }
        $product->variants()->create(['quantity' => 1, 'fingerprint' => fake()->unique()->sha1(), 'condition' => 'used', 'price' => 999.4, 'currency' => 'CZK',
            'stock_status' => 'in_stock', 'is_default' => false, 'is_active' => true]);
        $offers = $schema()[2];
        $this->assertSame([999, 1001], [$offers['lowPrice'], $offers['highPrice']]);
        $this->assertEqualsCanonicalizing([999, 1001], array_column($offers['offers'], 'price'));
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
        $this->assertStringContainsString('<title inertia>Elektronické přístroje — Ningready</title>', $html);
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
