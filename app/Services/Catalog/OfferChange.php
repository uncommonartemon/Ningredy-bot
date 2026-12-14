<?php

namespace App\Services\Catalog;

use App\Models\ProductVariant;

/**
 * What `Offers::sellAs()` did, for whoever tells about it: the configuration the items are in now, how many items it
 * was about, and the configuration they left - as it is now, or as it was when it was removed. `created`: the items
 * got a configuration made for them; `removed`: the one they left had nothing else of its own and went; `itself`: all
 * its items were chosen, and the configuration itself changed its condition and price.
 */
final readonly class OfferChange
{
    public function __construct(
        public ProductVariant $variant,
        public int $moved,
        public ProductVariant $source,
        public bool $created = false,
        public bool $removed = false,
        public bool $itself = false,
    ) {}
}
