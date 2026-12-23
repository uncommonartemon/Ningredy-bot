<?php

namespace Tests\Feature;

use App\Ai\Agents\MarketPriceAgent;
use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\CheckMarketPrices;
use App\Models\AiRun;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\ProductVariant;
use App\Models\TelegramUpdate;
use App\Services\Ai\ProductSearchCostBudget;
use App\Services\Products\ProductGalleryRecipeRouter;
use App\Services\Products\PublicProductUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Tools\Request as ToolRequest;
use Tests\TestCase;

/**
 * Live 2026-12-20: asked for the prices on the Czech market, the bot read its own catalog twice, then ran a whole product
 * search and left a draft. A question about prices is answered with prices.
 */
class CheckMarketPricesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Every host resolves to a public documentation address; nothing leaves the test.
        $this->app->instance(PublicProductUrl::class, new class extends PublicProductUrl
        {
            protected function lookup(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    public function test_the_market_is_counted_from_the_prices_its_pages_publish_and_no_card_is_built(): void
    {
        $result = $this->check([
            // The search misread the first price and saw none on the second page: the pages know better.
            $this->offer('https://a.example/ram', 3500) + ['page' => $this->page(3505)],
            $this->offer('https://b.example/ram', null) + ['page' => $this->page(2845)],
            $this->offer('https://c.example/ram', 990) + ['page' => $this->page(990, ['availability' => 'https://schema.org/SoldOut'])],
            ['kind' => 'ad', 'condition' => 'used'] + $this->offer('https://bazar.example/inzerat/1', 1200) + ['page' => '<p>Prodám paměť</p><b>1 200 Kč</b>'],
            ['kind' => 'comparison', 'price_to' => 4300] + $this->offer('https://srovnani.example/ram', 3300)
                + ['page' => $this->page(null, ['@type' => 'AggregateOffer', 'lowPrice' => 3308, 'highPrice' => 4206, 'offerCount' => 10])],
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame(['offers' => 2, 'lowest' => 2845, 'middle' => 3175, 'highest' => 3505,
            'without_vat' => ['lowest' => 2351, 'middle' => 2624, 'highest' => 2897]], $result['market']['new']);
        $this->assertSame([1, 1200], [$result['market']['second_hand']['offers'], $result['market']['second_hand']['middle']]);
        $this->assertSame([['srovnani.example', 3308, 4206, 10]],
            array_map(fn (array $row): array => [$row['shop'], $row['price'], $row['price_to'], $row['offers']], $result['comparisons']));
        // A thing sold out is named with its price and counted nowhere.
        $this->assertSame([[990, true], [1200, false], [2845, false], [3505, false]],
            array_map(fn (array $row): array => [$row['price'], $row['sold_out']], $result['offers']));
        $this->assertNotContains(false, array_column($result['offers'], 'checked'));

        $this->assertDatabaseCount(ProductDraft::class, 0);
        $run = AiRun::query()->sole();
        $this->assertSame(['completed', 'market_prices'], [$run->status, $run->activity['stage']]);
    }

    public function test_a_price_only_the_search_saw_is_kept_and_said_to_be_unchecked(): void
    {
        $result = $this->check([
            $this->offer('https://closed.example/ram', 3100) + ['page' => 403],
            $this->offer('https://silent.example/ram', 3200) + ['page' => '<script>var id = 3200;</script><p>Cena po přihlášení</p>'],
            $this->offer('https://nobody.example/ram', null) + ['page' => 403],
            // The module is gone from this shop, and its address leads to something else.
            $this->offer('https://gone.example/ram', 3300) + ['page' => str_replace('RAM 16GB', 'Brašna na notebook', $this->page(499))],
            ['kind' => 'comparison', 'price_to' => 4300] + $this->offer('https://srovnani.example/ram', 3000) + ['page' => 403],
        ]);

        $this->assertSame([[3100, false], [3200, false], [3300, false]], array_map(fn (array $row): array => [$row['price'], $row['checked']], $result['offers']));
        $this->assertSame([[3000, 4300, null, false]], array_map(fn (array $row): array => [$row['price'], $row['price_to'], $row['offers'], $row['checked']], $result['comparisons']));
        $this->assertStringContainsString('checked=false', $result['message']);
    }

    public function test_prices_without_vat_are_brought_to_the_prices_people_pay(): void
    {
        $result = $this->check([
            ['vat_included' => false] + $this->offer('https://wholesale.example/ram', 1000) + ['page' => 403],
            $this->offer('https://data.example/ram', 3683) + ['page' => $this->page(3043.81)],
            $this->offer('https://said.example/ram', null) + ['page' => $this->page(null, ['priceSpecification' => ['price' => 2000, 'priceCurrency' => 'CZK', 'valueAddedTaxIncluded' => false]])],
        ]);

        $this->assertSame([1210, 2420, 3683], array_column($result['offers'], 'price'));
        $this->assertSame([1000, 3044], [$result['market']['new']['without_vat']['lowest'], $result['market']['new']['without_vat']['highest']]);
    }

    public function test_of_a_page_that_sells_several_sizes_only_the_price_the_search_named_is_taken(): void
    {
        $sizes = ['@type' => 'AggregateOffer', 'lowPrice' => 1290, 'highPrice' => 2190];
        $result = $this->check([
            $this->offer('https://a.example/ssd', 2190) + ['page' => $this->page(null, $sizes)],
            $this->offer('https://b.example/ssd', null) + ['page' => $this->page(null, $sizes)],
        ]);

        $this->assertSame([['a.example', 2190, true]], array_map(fn (array $row): array => [$row['shop'], $row['price'], $row['checked']], $result['offers']));
    }

    public function test_other_currencies_are_named_apart_and_blocked_or_repeated_pages_are_not_offers(): void
    {
        app(ProductGalleryRecipeRouter::class)->blockDomain('blocked.example');
        $result = $this->check([
            ['currency' => 'EUR'] + $this->offer('https://shop.example.sk/ram', 120) + ['page' => $this->page(119.9, ['priceCurrency' => 'EUR'])],
            // The page shows crowns here and publishes euro for others: what stands on the page is taken.
            $this->offer('https://two.example/ram', 3000) + ['page' => $this->page(121, ['priceCurrency' => 'EUR'], '<b>3 000 Kč</b>')],
            $this->offer('https://two.example/ram#reviews', 3000) + ['page' => 403],
            $this->offer('https://blocked.example/ram', 10) + ['page' => $this->page(10)],
        ]);

        $this->assertSame([['shop.example.sk', 120, 'EUR']], array_map(fn (array $row): array => [$row['shop'], $row['price'], $row['currency']], $result['other_currencies']));
        $this->assertSame([['two.example', 3000, true]], array_map(fn (array $row): array => [$row['shop'], $row['price'], $row['checked']], $result['offers']));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'blocked.example'));
    }

    public function test_our_own_price_stands_beside_the_middle_of_goods_in_its_condition(): void
    {
        $product = Product::query()->create(['title' => 'ADATA 16GB DDR4', 'model' => 'AD4S320016G22-SGN', 'product_type' => 'component',
            'category_id' => Category::query()->where('slug', 'components')->firstOrFail()->id, 'status' => 'published', 'is_active' => true]);
        foreach (['new' => 2900, 'used' => null] as $condition => $price) {
            ProductVariant::query()->create(['product_id' => $product->id, 'fingerprint' => $condition, 'name' => $condition, 'sku' => 'AD4S320016G22-SGN',
                'condition' => $condition, 'price' => $price, 'currency' => 'CZK', 'is_default' => $condition === 'new', 'is_active' => true]);
        }

        $result = $this->check([$this->offer('https://a.example/ram', 3625) + ['page' => $this->page(3625)]], ['product_id' => $product->id]);

        $this->assertEquals(['new' => [2900, -20], 'used' => [null, null]],
            collect($result['our_offers'])->mapWithKeys(fn (array $row): array => [$row['condition'] => [$row['price'], $row['against_middle_percent']]])->all());
        MarketPriceAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, 'AD4S320016G22-SGN'));
    }

    public function test_a_market_without_offers_is_said_to_be_so(): void
    {
        $result = $this->check([], note: 'No offers of this model were found.');

        $this->assertTrue($result['ok']);
        $this->assertSame([[], [], []], [$result['market'], $result['offers'], $result['comparisons']]);
        $this->assertStringContainsString('не нашлось', $result['message']);
    }

    public function test_no_paid_search_starts_for_a_cancelled_request_or_past_the_limit_of_money(): void
    {
        MarketPriceAgent::fake()->preventStrayPrompts();
        $cancelled = $this->update();
        $cancelled->update(['cancel_requested_at' => now()]);
        $this->assertStringContainsString('запрос отменён', $this->answer($cancelled, ['what' => 'RAM'])['message']);

        $this->partialMock(ProductSearchCostBudget::class)->shouldReceive('exceeded')->andReturn(true);
        $this->assertStringContainsString('денежный лимит', $this->answer($this->update(), ['what' => 'RAM'])['message']);

        MarketPriceAgent::assertNeverPrompted();
        $this->assertDatabaseCount(AiRun::class, 0);
    }

    public function test_the_assistant_holds_the_tool_and_is_told_that_a_price_is_no_product_search(): void
    {
        $agent = new ServerAssistantAgent($this->update());

        $this->assertNotEmpty(array_filter([...$agent->tools()], fn (object $tool): bool => $tool instanceof CheckMarketPrices));
        $this->assertStringContainsString('never call ResearchProduct for a price', (string) $agent->instructions());
    }

    /**
     * @param  list<array<string, mixed>>  $offers  the agent's rows, each with what its page answers: its HTML or a status
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function check(array $offers, array $arguments = [], string $note = 'Compared new modules.'): array
    {
        $pages = [];
        foreach ($offers as $offer) {
            $pages[strtok((string) $offer['url'], '#')] ??= is_int($offer['page']) ? Http::response('', $offer['page'])
                : Http::response($offer['page'], 200, ['Content-Type' => 'text/html; charset=utf-8']);
        }
        Http::fake($pages);
        MarketPriceAgent::fake([['offers' => array_map(fn (array $offer): array => array_diff_key($offer, ['page' => 0]), $offers), 'note' => $note]]);

        return $this->answer($this->update(), ['what' => '16GB DDR4 SO-DIMM', ...$arguments]);
    }

    /** @param array<string, mixed> $arguments */
    private function answer(TelegramUpdate $update, array $arguments): array
    {
        return json_decode((string) (new CheckMarketPrices($update))->handle(new ToolRequest($arguments)), true);
    }

    /** @return array<string, mixed> */
    private function offer(string $url, ?int $price): array
    {
        return ['url' => $url, 'title' => 'RAM 16GB', 'kind' => 'shop', 'price' => $price, 'price_to' => null, 'currency' => 'CZK',
            'vat_included' => null, 'condition' => 'new', 'sold_out' => false];
    }

    /** @param array<string, mixed> $offer */
    private function page(int|float|null $price, array $offer = [], string $body = ''): string
    {
        return '<html><head><script type="application/ld+json">'.json_encode(['@type' => 'Product', 'name' => 'RAM 16GB',
            'offers' => ['@type' => 'Offer', 'priceCurrency' => 'CZK', ...($price === null ? [] : ['price' => $price]), ...$offer]]).'</script></head><body>'.$body.'</body></html>';
    }

    private function update(): TelegramUpdate
    {
        return TelegramUpdate::query()->create(['update_id' => random_int(1000, 900000), 'telegram_user_id' => '111', 'chat_id' => '222',
            'message_id' => 1, 'text' => 'проанализируй цены на рынке', 'payload' => [], 'status' => 'processing']);
    }
}
