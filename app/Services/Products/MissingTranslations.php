<?php

namespace App\Services\Products;

use App\Jobs\TranslateCatalogNames;
use App\Jobs\TranslateProductText;
use App\Services\Catalog\CatalogNames;

/**
 * What of the catalog lacks one of the shop's languages, and asking for all of it at once: one count and one start for the
 * admin's button and the chat (decision of 2026-12-22). The schedule asks for the same by itself, but repeats what a
 * request left unfilled only after some hours; asked for by a person, it is asked again now.
 */
class MissingTranslations
{
    public function __construct(private readonly CatalogTextTranslator $cards, private readonly CatalogNames $names) {}

    /** @return array{products: int, names: int} */
    public function count(): array
    {
        return ['products' => count($this->cards->pendingProductIds()), 'names' => count($this->names->missing())];
    }

    /**
     * Starts the paid work, off the request that asked for it.
     *
     * @return array{products: int, names: int} how much was asked for
     */
    public function ask(): array
    {
        $ids = $this->cards->pendingProductIds();
        foreach ($ids as $id) {
            TranslateProductText::dispatch($id)->afterCommit();
        }
        // Names of categories, groups and characteristics: asked again even if an earlier request left some of them unfilled.
        $names = count($this->names->missing());
        if ($names > 0) {
            TranslateCatalogNames::dispatch(askAgain: true)->afterCommit();
        }

        return ['products' => count($ids), 'names' => $names];
    }
}
