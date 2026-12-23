<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\RecordsOperations;
use App\Models\Product;
use App\Models\TelegramUpdate;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

class SetProductActive implements Tool
{
    use RecordsOperations;

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'Take a catalog product off sale (active=false) or put it back on sale (active=true). Off sale the product sleeps: '
            .'the public catalog no longer shows it, while its card, photos, characteristics and the books stay, because the same '
            .'product comes in again. This is not a deletion and needs no confirmation. Back on sale, a product without a price '
            .'is still not shown on the site (shown_on_site=false, not_shown_reason=no_price) until it gets one; one whose configuration '
            .'with a price is switched off (not_shown_reason=priced_variant_inactive) has its price and is shown once that configuration '
            .'is switched on (product_variants.is_active); one without units (not_shown_reason=sold_out) is shown by itself when units come. '
            .'A sold-out product leaves the site by itself: do not take it off sale for that, or it will not come back by itself.';
    }

    public function handle(Request $request): Stringable|string
    {
        $productId = $request->integer('product_id');
        $active = $request->boolean('active');

        $result = $this->recordOperation(
            $this->update,
            class_basename(self::class),
            $active ? 'activate_product' : 'deactivate_product',
            ['product_id' => $productId, 'active' => $active],
            function () use ($productId, $active): array {
                $product = Product::query()->find($productId);
                throw_if(! $product, ModelNotFoundException::class, 'Product not found.');
                $active ? $product->putBackOnSale() : $product->takeOffSale();

                // Back on sale is not yet on the site for a product without a price, or with its configuration that has
                // a price switched off (decision of 2026-12-19), or without units (2026-12-23): shown_on_site and its reason say so.
                return ['product_id' => $product->id, 'title' => $product->title, 'active' => $product->is_active,
                    ...$product->siteState(), 'in_stock' => (int) $product->variants()->sum('quantity')];
            },
            Product::class,
            $productId,
        );

        return $this->json($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->integer()->required(),
            'active' => $schema->boolean()->required(),
        ];
    }
}
