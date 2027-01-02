<?php

namespace App\Services\Catalog;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * What the start page may say the shop sells, read from the products and their categories: a word for goods the catalog
 * does not hold is not said (decision of 2026-12-27). The words themselves are in resources/js/i18n.js (`home.titles`,
 * `home.sorts`) and StorefrontHead.
 */
final class HomeGoods
{
    /** The sorts of goods the heading names, in the order they are said. */
    private const SORTS = ['laptop', 'component', 'other'];

    /** The kinds the page has a word of its own for, and the icons and addresses their categories go by. */
    private const KINDS = ['ssd' => ['ssd'], 'ram' => ['ram', 'memory'], 'cpu' => ['cpu', 'processor', 'processors'], 'gpu' => ['gpu', 'graphics-card', 'graphics-cards'],
        'laptop' => ['laptop', 'laptops', 'notebook', 'notebooks']];

    /** A shop types its monitors as parts; nobody who reads «components» looks for one. */
    private const NOT_PARTS = ['monitor', 'monitors', 'display'];

    /** @var Collection<int, list<string>> category id => its names */
    private readonly Collection $names;

    private readonly CategoryWays $ways;

    /** @param  Collection<int, Product>  $products  with id, category_id and product_type */
    public function __construct(CategoryWays $ways, private readonly Collection $products)
    {
        $this->ways = $ways;
        $this->names = $ways->categories()->mapWithKeys(fn (Category $category): array => [$category->id => $ways->iconKeys($category)]);
    }

    /** @return list<string> of SORTS, those held */
    public function sorts(): array
    {
        $held = $this->products->map(fn (Product $product): string => match (true) {
            $product->product_type === 'laptop' => 'laptop',
            $product->product_type === 'component' && ! $this->goesBy($product->category_id, self::NOT_PARTS) => 'component',
            default => 'other',
        })->unique()->all();

        return array_values(array_intersect(self::SORTS, $held));
    }

    /** The key of the page's own word for the kind («paměti», «SSD»); null for one it calls as the shop does. */
    public function wordOf(Category $category): ?string
    {
        // By its own names, not by its shelf's: what stands under the laptops is not one of them.
        $own = $this->ways->iconKeys($category, 1);

        return collect(self::KINDS)->search(fn (array $names): bool => array_intersect($own, $names) !== []) ?: null;
    }

    public function wordOfId(int $category): ?string
    {
        $found = $this->ways->categories()->firstWhere('id', $category);

        return $found === null ? null : $this->wordOf($found);
    }

    /** @param  list<string>  $names */
    private function goesBy(?int $category, array $names): bool
    {
        return array_intersect($names, $this->names[$category] ?? []) !== [];
    }
}
