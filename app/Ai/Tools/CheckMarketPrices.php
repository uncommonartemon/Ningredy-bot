<?php

namespace App\Ai\Tools;

use App\Ai\Agents\MarketPriceAgent;
use App\Models\AiRun;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\TelegramUpdate;
use App\Services\Ai\AiErrorPresenter;
use App\Services\Ai\AiSettings;
use App\Services\Ai\ProductSearchCancellation;
use App\Services\Ai\ProductSearchCostBudget;
use App\Services\Ai\ProductSearchTimeBudget;
use App\Services\Ai\StreamingProductResearch;
use App\Services\Catalog\MarketPrices;
use App\Services\Catalog\ShopCurrency;
use App\Services\Products\ProductSourcePriority;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Streaming\Events\ProviderToolEvent;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * What others ask for a thing today (decision of 2026-12-22). Live 2026-12-20: asked for the prices on the Czech market, the
 * bot looked into its own catalog twice and then ran a whole product search - thirteen paid calls, photographs checked, a
 * draft nobody wanted - to say four numbers. This is one paid answer that names pages, and the server reads their prices.
 */
class CheckMarketPrices implements Tool
{
    /** The searches get two minutes of it: the last 150 seconds of an answer are kept for writing it (`StreamingProductResearch`). */
    private const int SECONDS = 270;

    private const array CONDITIONS = ['new', 'used', 'any'];

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'What a model or a kind of goods sells for today on the internet: offers of Czech shops, price comparison sites and, for used goods, classifieds. '
            .'Returns the range and the middle in CZK with VAT and without it, new and second-hand apart, and every offer with its link. '
            .'It only looks: no draft, no change of our price. One paid search: call it once per question, with everything the operator named in "what".';
    }

    public function handle(Request $request): Stringable|string
    {
        $what = trim((string) $request->string('what'));
        $condition = in_array($request['condition'] ?? null, self::CONDITIONS, true) ? (string) $request['condition'] : 'any';
        $product = $request->integer('product_id') > 0 ? Product::query()->with(['brand', 'variants'])->find($request->integer('product_id')) : null;
        if ($request->integer('product_id') > 0 && $product === null) {
            return $this->json(['ok' => false, 'error' => 'Product not found.']);
        }
        if ($what === '' && $product === null) {
            return $this->json(['ok' => false, 'error' => 'Say what to look for: a model or a kind of goods.']);
        }
        $refusal = $this->refusal();
        if ($refusal !== null) {
            return $this->json(['ok' => false, 'message' => 'Цены не посмотрены: '.$refusal.' Скажи это оператору этими словами.']);
        }

        try {
            $answer = $this->ask($what, $condition, $product);
        } catch (Throwable $exception) {
            report($exception);

            return $this->json(['ok' => false, 'message' => 'Цены не посмотрены: '.app(AiErrorPresenter::class)->present($exception)['message'].' Скажи это оператору этими словами.']);
        }
        $market = app(MarketPrices::class)->of($answer['offers']);

        return $this->json([
            'ok' => true,
            'what' => $what !== '' ? $what : $product->title,
            'currency' => ShopCurrency::CODE,
            'vat_percent' => MarketPrices::VAT_PERCENT,
            ...$market,
            ...($product === null ? [] : ['our_offers' => $this->ours($product, $market['market'])]),
            'note' => $answer['note'],
            'message' => $market['market'] === [] && $market['comparisons'] === []
                ? 'Предложений в продаже с ценой в кронах не нашлось: скажи это и назови, что нашлось (offers с sold_out=true, other_currencies). Числа не придумывай.'
                : 'Ответь коротко: сколько предложений, от и до, середина (middle) — с DPH и без DPH; новые и б/у отдельно; сравнение цен (comparisons) — отдельной строкой. '
                    .'До пяти ссылок, каждая своей строкой: магазин, цена, адрес как есть, без разметки. checked=false — цена из поиска, на самой странице её проверить не удалось: скажи это. '
                    .'Чисел, которых здесь нет, не называй. Свою цену предложи, если о ней спросили; записывай её только по слову оператора (UpdateVariant).',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'what' => $schema->string()->max(500)->required()->description('What to price, as a buyer would search for it: the model with its code («ADATA AD4S320016G22-SGN»), or a kind of goods with everything named («16GB DDR4 SO-DIMM 3200 MHz»).'),
            'condition' => $schema->string()->enum(self::CONDITIONS)->description('new or used when the operator said so or the product is sold so; any otherwise.'),
            'product_id' => $schema->integer()->description('Our product the question is about, when it is about one.'),
        ];
    }

    /** Why a paid search is not started now, in words for the operator; null when it may. */
    private function refusal(): ?string
    {
        return match (true) {
            app(ProductSearchCancellation::class)->isCancelled($this->update->id) => 'запрос отменён.',
            app(ProductSearchCostBudget::class)->exceeded($this->update->id) => 'денежный лимит этого запроса исчерпан.',
            ! app(ProductSearchTimeBudget::class)->canStart($this->update->id, 60) => 'лимит времени этого запроса исчерпан.',
            default => null,
        };
    }

    /** @return array{offers: list<array<string, mixed>>, note: string} */
    private function ask(string $what, string $condition, ?Product $product): array
    {
        $settings = app(AiSettings::class);
        $provider = $settings->providerFor('product_research');
        $model = $settings->modelFor('product_research');
        $prompt = (string) json_encode([
            'look_for' => $what !== '' ? $what : $product->title,
            'condition' => $condition,
            'today' => now()->toDateString(),
            ...($product === null ? [] : ['our_product' => ['title' => $product->title, 'brand' => $product->brand?->name, 'model' => $product->model,
                'codes' => $product->variants->flatMap(fn (ProductVariant $variant): array => [$variant->sku, $variant->mpn, $variant->gtin])->filter()->unique()->values()->all()]]),
            'excluded_domains' => app(ProductSourcePriority::class)->blockedDomains(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $run = AiRun::query()->create(['telegram_update_id' => $this->update->id, 'provider' => $provider, 'model' => $model,
            'status' => 'running', 'prompt' => $prompt, 'started_at' => now(), 'activity' => ['stage' => 'market_prices']]);
        $searches = [];

        try {
            $response = app(StreamingProductResearch::class)->prompt(
                MarketPriceAgent::make(telegramUpdateId: $this->update->id), $prompt, $provider, $model,
                app(ProductSearchTimeBudget::class)->timeoutFor($this->update->id, min(self::SECONDS, $settings->productResearchTimeoutSeconds())),
                $settings->productResearchIdleTimeoutSeconds(),
                function ($event) use (&$searches, $run): void {
                    if ($event instanceof ProviderToolEvent && $event->type === 'web_search_call' && $event->itemId !== '') {
                        $searches[$event->itemId] = true;
                        $run->update(['usage' => ['web_search_calls' => count($searches)], 'last_activity_at' => now()]);
                    }
                },
            );
            $data = Validator::make($response->toArray(), [
                'offers' => ['present', 'array', 'max:'.MarketPriceAgent::OFFERS],
                'offers.*' => ['array'],
                'note' => ['present', 'nullable', 'string'],
            ])->validate();
            $run->update(['invocation_id' => $response->invocationId, 'status' => 'completed', 'response' => $data, 'completed_at' => now(),
                'usage' => [...$response->usage->toArray(), 'web_search_calls' => count($searches)]]);
        } catch (Throwable $exception) {
            $run->update(['status' => 'failed', 'error' => mb_substr($exception->getMessage(), 0, 2000), 'completed_at' => now()]);

            throw $exception;
        }

        return ['offers' => array_values($data['offers']), 'note' => (string) $data['note']];
    }

    /**
     * What we ask for the same product, beside the market's middle for goods in that condition.
     *
     * @param  array<string, array<string, mixed>>  $market
     * @return list<array<string, mixed>>
     */
    private function ours(Product $product, array $market): array
    {
        return $product->variants->where('is_active', true)->map(function (ProductVariant $variant) use ($market): array {
            $middle = $market[$variant->condition === 'new' ? 'new' : 'second_hand']['middle'] ?? null;
            $price = (float) $variant->price;

            return ['product_variant_id' => $variant->id, 'name' => $variant->name, 'condition' => $variant->condition,
                'price' => $price > 0 ? $price : null, 'currency' => $variant->currency,
                'against_middle_percent' => $price > 0 && $middle > 0 && $variant->currency === ShopCurrency::CODE ? (int) round(($price / $middle - 1) * 100) : null];
        })->values()->all();
    }

    /** @param array<string, mixed> $data */
    private function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
