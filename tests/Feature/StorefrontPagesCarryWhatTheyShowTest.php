<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\Carts;
use App\Services\Catalog\CategoryStandard;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Whatever a page is given stands in its source for anybody to read, shown or not. So the shop's own books - the pages a
 * product was researched on, purchase prices, suppliers, notes - are never given to one, and a page is not made to carry
 * what it does not draw.
 */
class StorefrontPagesCarryWhatTheyShowTest extends TestCase
{
    use RefreshDatabase;

    /** Names under which the shop keeps what is its own. */
    private const array INTERNAL = ['sources', 'source_type', 'source_url', 'retrieved_at', 'photo_source_context', 'verification_notes',
        'purchase_price', 'purchased_at', 'supplier', 'supplier_id', 'serial_number', 'stock_units', 'group_prices', 'attention_note', 'note', 'customer_id'];

    public function test_no_page_with_a_product_gives_away_where_it_was_researched_or_bought(): void
    {
        $product = $this->product('Drive One');
        $other = $this->product('Drive Two');
        $address = "/products/{$product->slug}";

        // The page itself, the same page as a visit inside the shop gets it, and «more» asked for alone.
        $whole = $this->get($address)->assertOk()->viewData('page');
        $visit = $this->inertia($address)->json();
        $more = $this->inertia($address, ['X-Inertia-Partial-Component' => 'Products/Show', 'X-Inertia-Partial-Data' => 'more'])->json();
        $this->assertSame([$other->id], array_column($whole['props']['more'], 'id'));
        $this->assertSame([$other->id], array_column($more['props']['more'], 'id'));
        $answers = ['the page' => $whole, 'the visit' => $visit, 'more' => $more];
        foreach (['/', '/catalog'] as $page) {
            $answers[$page] = $this->get($page)->assertOk()->viewData('page');
        }
        foreach (['/search/suggest?q=drive', '/search/suggest?q=drive&offers=1'] as $asked) {
            $answers[$asked] = $this->getJson($asked)->assertOk()->json();
            $this->assertNotSame([], $answers[$asked]['items']);
        }

        foreach ($answers as $name => $answer) {
            $this->assertNothingInternal(json_decode(json_encode($answer), true), $name);
        }
        // Beside the page's data the head and the structured data speak of the product too.
        $this->assertStringNotContainsString('elsewhere.example', $this->get($address)->getContent());
        // The list for search engines names every product by its address and by nothing else of the shop's.
        $sitemap = $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString($address, $sitemap);
        $this->assertStringNotContainsString('elsewhere.example', $sitemap);
        $this->assertStringNotContainsString('For the shop only', $sitemap);
    }

    public function test_no_answer_of_a_cart_gives_away_where_its_goods_were_researched_or_bought(): void
    {
        $first = $this->product('Drive One')->variants()->firstOrFail()->id;
        $second = $this->product('Drive Two')->variants()->firstOrFail()->id;
        // Two carts the shop put together, each with whom it is for in the shop's own words.
        $code = app(Carts::class)->compose([['variant_id' => $first], ['variant_id' => $second]], null, 'For the shop only')->code;
        $former = app(Carts::class)->compose([['variant_id' => $first]], null, 'For the shop only')->code;

        // The pages: no cart at all, no current cart but a former one, a cart with lines, an address that is no cart's.
        $pages = ['no cart' => ['/cart', null, 200, 0], 'a former cart' => ['/cart', ",{$code}", 200, 0],
            'a cart' => ["/cart/{$code}", "{$code},{$former}", 200, 2], 'a cart that is gone' => ['/cart/2222222222', $code, 404, 0]];
        foreach ($pages as $name => [$address, $cookie, $status, $lines]) {
            $response = $this->fromBrowser($cookie, 'GET', $address)->assertStatus($status);
            $props = $response->viewData('page')['props'];
            $this->assertCount($lines, $props['shown']['lines'] ?? [], $name);
            $this->assertCount($cookie === null ? 0 : 1, $props['others'], $name);
            $this->assertNothingInternal(json_decode(json_encode($response->viewData('page')), true), $name);
            // The head speaks of the goods too: a link preview names them.
            $this->assertStringNotContainsString('elsewhere.example', $response->getContent());
            $this->assertStringNotContainsString('For the shop only', $response->getContent());
        }

        // What the header's panel, the shop's buttons and the page's own controls get: each answer is the whole cart.
        $answers = [
            ['GET', '/cart/state', [], 200, 2],
            ['GET', "/cart/state?code={$former}", [], 200, 1],
            ['POST', '/cart/items', ['variant_id' => $first], 422, 2],
            ['POST', "/cart/{$code}/items", ['variant_id' => $first], 422, 2],
            ['PUT', "/cart/{$code}/items/{$first}", ['quantity' => 1], 200, 2],
            ['DELETE', "/cart/{$code}/items/{$first}", [], 200, 1],
            ['POST', "/cart/{$code}/items", ['variant_id' => $first], 200, 2],
            ['POST', '/cart/items', ['variant_id' => $first, 'start' => true], 200, 1],
        ];
        foreach ($answers as [$method, $address, $data, $status, $lines]) {
            $answer = $this->fromBrowser($code, $method, $address, $data)->assertStatus($status)->json();
            $this->assertCount($lines, $answer['cart']['lines'], "{$method} {$address}");
            $this->assertNothingInternal($answer, "{$method} {$address}");
        }
    }

    public function test_the_product_page_does_not_even_read_the_research_list(): void
    {
        $product = $this->product('Drive One');
        $read = [];
        DB::listen(function (QueryExecuted $query) use (&$read): void {
            $read[] = $query->sql;
        });

        $this->get("/products/{$product->slug}")->assertOk();

        $this->assertNotSame([], $read);
        $this->assertSame([], array_values(array_filter($read, fn (string $sql): bool => str_contains($sql, 'product_sources'))));
    }

    public function test_the_start_page_carries_its_new_arrivals_as_short_as_its_other_products(): void
    {
        $this->product('Drive One');

        $props = $this->get('/')->assertOk()->viewData('page')['props'];

        $this->assertSame(['id', 'url', 'title', 'translations', 'condition', 'brand', 'price', 'own_price', 'price_from', 'currency', 'stock_status', 'image', 'image_set'],
            array_keys($props['arrivals'][0]));
        $this->assertSame(array_keys($props['picks']['ssd'][0]), array_keys($props['arrivals'][0]));
    }

    public function test_the_start_page_compares_and_opens_offers_without_the_shops_books(): void
    {
        $size = AttributeDefinition::query()->firstOrCreate(['key' => 'form_factor'], ['label' => 'Size', 'data_type' => 'text', 'is_filterable' => true, 'is_variant' => false]);
        app(CategoryStandard::class)->syncForm(Category::query()->where('slug', 'ssd')->firstOrFail(), [['attribute_definition_id' => $size->id, 'is_required' => false]]);
        // Of goods that are all alike one pair is shown, with the cheapest new one: two sizes make two.
        foreach (['used', 'used', 'new', 'new', 'new', 'new'] as $number => $condition) {
            $product = $this->product("Drive {$number}");
            $product->variants()->update(['condition' => $condition, 'price' => 1000 + 300 * $number]);
            AttributeValue::query()->create(['attribute_definition_id' => $size->id, 'product_id' => $product->id, 'value' => ['M.2 2280', 'M.2 2230'][$number % 2]]);
        }

        $props = $this->get('/')->assertOk()->viewData('page')['props'];

        // Each of the answers is there to be looked through.
        $this->assertCount(2, $props['doors']['kinds'][0]['doors']);
        $this->assertCount(2, $props['pairs']);
        $this->assertCount(3, $props['budgets']['ranges']);
        $this->assertNothingInternal(json_decode(json_encode($props), true), 'the start page');
        $this->assertSame(['id', 'url', 'title', 'translations', 'condition', 'currency', 'image', 'image_set', 'price'], array_keys($props['pairs'][0]['offers'][0]));
    }

    /** @param array<string, string> $headers */
    private function inertia(string $address, array $headers = [])
    {
        $version = app(HandleInertiaRequests::class)->version(Request::create('/'));

        return $this->get($address, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version, ...$headers])
            ->assertOk()->assertHeader('X-Inertia', 'true');
    }

    /**
     * A request of a browser that remembers these carts, the current one first: a page is opened, anything else is asked
     * for as the page's scripts do. Each has its own services, as on the server.
     *
     * @param  array<string, mixed>  $data
     */
    private function fromBrowser(?string $carts, string $method, string $address, array $data = []): TestResponse
    {
        $this->app->forgetScopedInstances();
        $this->defaultCookies = $carts === null ? [] : [Carts::COOKIE => $carts];

        return $method === 'GET' && ! str_starts_with($address, '/cart/state')
            ? $this->get($address) : $this->withCredentials()->json($method, $address, $data);
    }

    /** Walks everything the answer holds, however deep. */
    private function assertNothingInternal(mixed $value, string $where): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $inner) {
                $this->assertNotContains($key, self::INTERNAL, "{$where}: {$key}");
                $this->assertNothingInternal($inner, "{$where}.{$key}");
            }

            return;
        }
        if (is_string($value)) {
            $this->assertStringNotContainsString('For the shop only', $value, $where);
            preg_match_all('~(?:https?:)?//([^/\s"\'<>?#]+)~i', $value, $hosts);
            $this->assertSame([], array_values(array_diff($hosts[1], [parse_url(url('/'), PHP_URL_HOST)])), "{$where}: {$value}");
        }
    }

    /** A product with everything the shop knows of it and does not say. */
    private function product(string $title): Product
    {
        $brand = Brand::query()->firstOrCreate(['slug' => 'drives'], ['name' => 'Drives']);
        $product = Product::query()->create(['category_id' => Category::query()->where('slug', 'ssd')->value('id'), 'brand_id' => $brand->id,
            'title' => $title, 'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now(),
            'attention_at' => now(), 'attention_note' => 'For the shop only']);
        $offer = $product->variants()->create(['quantity' => 1, 'condition' => 'new', 'price' => 1000, 'currency' => 'CZK',
            'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true]);
        $offer->stockUnits()->firstOrFail()->update(['purchase_price' => 700, 'purchased_at' => now(), 'supplier' => 'For the shop only']);
        $product->sources()->create(['title' => 'For the shop only', 'url' => 'https://shop.elsewhere.example/drive', 'domain' => 'shop.elsewhere.example',
            'source_type' => 'retailer', 'retrieved_at' => now()]);
        $product->media()->create(['type' => 'image', 'disk' => 'public', 'path' => "products/{$product->id}/one.webp", 'is_primary' => true,
            'alt' => 'For the shop only', 'source_url' => 'https://pictures.elsewhere.example/drive.jpg', 'verification_status' => 'verified',
            'verification_notes' => 'For the shop only', 'photo_source_context' => ['url' => 'https://shop.elsewhere.example/drive', '_photo_applicability' => [
                'verdict' => 'compatible', 'source_model' => 'Drive', 'reason' => 'For the shop only', 'differences' => ['For the shop only']]]]);

        return $product;
    }
}
