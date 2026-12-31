<?php

namespace App\Filament\Support;

use App\Filament\Resources\Products\ProductResource;
use App\Filament\Schemas\ProductSaleActions;
use App\Models\Product;
use Livewire\Attributes\On;

/**
 * A page whose report may offer «Вернуть в продажу» (`SiteNotice::actions()`): the button of the notification reaches the
 * page as an event, and the page puts the product back through the one switch (decision of 2026-12-30).
 */
trait PutsBackOnSale
{
    #[On(SiteNotice::PUT_BACK)]
    public function putBackOnSaleFromNotice(int $product): void
    {
        $found = Product::query()->find($product);
        // Asked again: the notice may be older than the last press.
        if ($found === null || $found->isOnSale() || ! ProductResource::canEdit($found)) {
            return;
        }
        ProductSaleActions::putBack($found)->send();
        $this->productPutBack($found);
    }

    /** For a page that shows the product and must be told. */
    protected function productPutBack(Product $product): void {}
}
