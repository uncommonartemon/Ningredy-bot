<?php

namespace App\Jobs;

use App\Models\Product;
use App\Services\Catalog\AttributeValueKeeper;
use App\Services\Products\CatalogTextTranslator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * The keeper of values looks at a product that has just been written (decision of 2026-12-02):
 * a value its category already holds in another spelling takes that spelling. Off the request
 * that wrote the product, so an approval never waits for a model.
 */
class FileCharacteristicValues implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public int $productId)
    {
        $this->onQueue('default');
    }

    public function handle(AttributeValueKeeper $keeper, CatalogTextTranslator $translator): void
    {
        $product = Product::query()->find($this->productId);
        if ($product === null) {
            return;
        }
        try {
            $changes = $keeper->fileProduct($product);
        } catch (Throwable $exception) {
            // The values stay as the card wrote them; «catalog:file-values» looks at the shelf again.
            report($exception);

            return;
        }
        // A value rewritten as a cell that has no translation yet is translated like any new text.
        if ($changes !== [] && $translator->lacksTranslations($product->fresh())) {
            TranslateProductText::dispatch($product->id);
        }
    }
}
