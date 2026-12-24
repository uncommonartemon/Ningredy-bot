<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\RecordsOperations;
use App\Ai\Tools\Concerns\TellsOffers;
use App\Exceptions\CodeHeldByAnotherProductException;
use App\Jobs\TranslateProductText;
use App\Models\ProductVariant;
use App\Models\TelegramUpdate;
use App\Services\Catalog\SiteChange;
use App\Services\Products\ProductCondition;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * A configuration changed as a whole: its price, its condition, its codes - every item of it at once. A configuration
 * is an offer (decision of 2026-12-13), so when the product has other offers, a change of price or condition says which
 * stayed as they were; some items sold otherwise are `OfferUnits`, items that came are `ReceiveStock`. Its quantity is
 * not written here: it is the number of its items in stock (decision of 2026-12-12), and a quantity raised by hand made
 * items nothing was known of, while a quantity lowered by hand recorded a sale nobody made.
 */
class UpdateVariant implements Tool
{
    use RecordsOperations;
    use TellsOffers;

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'Update a concrete product variant (a configuration) as a whole, every item of it: price, currency, stock status, color, '
            .'name, SKU, part number (mpn), EAN (gtin), condition, warranty in months. Requires variant ID. Returns the product\'s state after '
            .'the change, as SearchCatalog does: on_sale, shown_on_site and not_shown_reason (not_published, off_sale, priced_variant_inactive, '
            .'no_price, sold_out: nothing in stock to sell), and left_site or back_on_site when this change took it off the site or brought it back. A price above zero is a price; 0 is none. When the product has other offers and the price or the condition changes, '
            .'`other_offers` names them, each with its condition, price (null: none) and count: they did not change. Some of the items in '
            .'another condition or at another price are OfferUnits. The quantity is not written here: it follows the items - items that came '
            .'are ReceiveStock, items that left RecordSale or WriteOffStock. A code or a condition that brings the code into another product\'s '
            .'place is refused with that product named in `held_by`.';
    }

    public function handle(Request $request): Stringable|string
    {
        $variantId = $request->integer('variant_id');
        if (($request['quantity'] ?? null) !== null) {
            return $this->json(['ok' => false, 'error' => 'The quantity follows the items in stock: items that came are ReceiveStock, items that left RecordSale or WriteOffStock.']);
        }
        $changes = array_filter($request->all(['price', 'currency', 'stock_status', 'color', 'name', 'sku', 'mpn', 'gtin', 'condition', 'warranty_months']), fn ($value) => $value !== null);
        if ($changes === []) {
            return $this->json(['ok' => false, 'error' => 'No editable fields supplied.']);
        }
        if (isset($changes['condition']) && ! in_array($changes['condition'], ProductCondition::VALUES, true)) {
            return $this->json(['ok' => false, 'error' => 'condition must be one of: '.implode(', ', ProductCondition::VALUES)]);
        }
        if (isset($changes['warranty_months']) && (! is_numeric($changes['warranty_months']) || (int) $changes['warranty_months'] < 0)) {
            return $this->json(['ok' => false, 'error' => 'warranty_months must be a non-negative integer']);
        }
        if (isset($changes['price']) && (! is_numeric($changes['price']) || (float) $changes['price'] < 0)) {
            return $this->json(['ok' => false, 'error' => 'price must be a non-negative number']);
        }
        if (isset($changes['currency'])) {
            $changes['currency'] = mb_strtoupper((string) $changes['currency']);
            if (preg_match('/^[A-Z]{3}$/', $changes['currency']) !== 1) {
                return $this->json(['ok' => false, 'error' => 'currency must be a 3-letter ISO code']);
            }
        }
        if (isset($changes['stock_status']) && ! in_array($changes['stock_status'], ['in_stock', 'out_of_stock', 'preorder', 'unknown'], true)) {
            return $this->json(['ok' => false, 'error' => 'Invalid stock_status']);
        }

        $retranslate = null;
        try {
            $result = $this->recordOperation(
                $this->update,
                class_basename(self::class),
                'update_product_variant',
                ['variant_id' => $variantId, 'changes' => $changes],
                function () use ($variantId, $changes, &$retranslate): array {
                    $variant = ProductVariant::query()->find($variantId);
                    throw_if(! $variant, ModelNotFoundException::class, 'Product variant not found.');
                    $site = SiteChange::ofProducts([$variant->product_id]);
                    $variant->update($changes);
                    $retranslate = $variant->wasChanged(['name', 'color']) ? (int) $variant->product_id : null;
                    // The product's other offers stayed as they were: the answer can say so instead of «all at 1400». One switched
                    // on without a price is named too, with none: it is the one a price is given to next.
                    $others = array_intersect_key($changes, ['price' => true, 'condition' => true]) === [] ? []
                        : ProductVariant::query()->where('product_id', $variant->product_id)->whereKeyNot($variant->id)->where('is_active', true)
                            ->orderByDesc('is_default')->orderBy('id')->get()->map(fn (ProductVariant $other): array => self::offer($other))->all();

                    // Whether the site shows the product now, read after the change: a price brings a product on sale
                    // and with units to the site, a price of 0 is none (decision of 2026-12-19), and one taken off sale stays off it.
                    return ['variant_id' => $variant->id, 'product_id' => $variant->product_id, 'changed' => array_keys($changes),
                        ...$variant->product->siteState(), ...$site->facts((int) $variant->product_id),
                        ...($others === [] ? [] : ['offer' => self::offer($variant), 'other_offers' => $others])];
                },
                ProductVariant::class,
                $variantId,
            );
        } catch (CodeHeldByAnotherProductException $exception) {
            // One code in one condition belongs to one product (decision of 2026-12-13): said in words, with the holder named.
            return $this->json(['ok' => false, 'refused' => $exception->getMessage(), 'held_by' => ['product_id' => $exception->holder->product_id,
                'title' => $exception->holder->product?->title, 'variant_id' => $exception->holder->id, 'field' => $exception->field,
                'code' => $exception->holder->getAttribute($exception->field), 'condition' => $exception->holder->condition]]);
        }
        // A configuration's name and colour are read by buyers: the old translation went with the
        // change, and the shop's languages are made again from the new words, off this request.
        if ($retranslate !== null) {
            TranslateProductText::dispatch($retranslate);
        }

        return $this->json($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'variant_id' => $schema->integer()->required(),
            'price' => $schema->number(),
            'currency' => $schema->string(),
            'stock_status' => $schema->string()->enum(['in_stock', 'out_of_stock', 'preorder', 'unknown']),
            'color' => $schema->string(),
            'name' => $schema->string(),
            'sku' => $schema->string(),
            'mpn' => $schema->string(),
            'gtin' => $schema->string(),
            'condition' => $schema->string()->enum(ProductCondition::VALUES),
            'warranty_months' => $schema->integer(),
        ];
    }
}
