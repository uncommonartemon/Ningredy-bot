<?php

namespace App\Services\Catalog;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * What the start page may say the shop sells, read from the products and their categories: a word for goods the catalog
 * does not hold is not said (decision of 2026-12-27). The words themselves are in resources/js/i18n.js (`home.titles`,
 * `home.ways`) and StorefrontHead.
 */
final class HomeGoods
{
    /** The sorts of goods the heading and the way to new goods name, in the order they are said. */
    private const SORTS = ['laptop', 'component', 'other'];

    /** The parts named one by one, in the order they are said, and the icons and addresses their categories go by. */
    private const PARTS = ['ssd' => ['ssd'], 'ram' => ['ram', 'memory'], 'cpu' => ['cpu', 'processor', 'processors'], 'gpu' => ['gpu', 'graphics-card', 'graphics-cards']];

    /** A shop types its monitors as parts; nobody who reads «components» looks for one. */
    private const NOT_PARTS = ['monitor', 'monitors', 'display'];

    /** @var Collection<int, list<string>> category id => its names */
    private readonly Collection $names;

    /** @param  Collection<int, Product>  $products  with id, category_id and product_type */
    public function __construct(CategoryWays $ways, private readonly Collection $products)
    {
        $this->names = $ways->categories()->mapWithKeys(fn (Category $category): array => [$category->id => $ways->iconKeys($category)]);
    }

    /**
     * @param  Collection<int, int>|null  $ids  only among these products
     * @return list<string> of SORTS, those held
     */
    public function sorts(?Collection $ids = null): array
    {
        $held = $this->among($ids)->map(fn (Product $product): string => match (true) {
            $product->product_type === 'laptop' => 'laptop',
            $product->product_type === 'component' && ! $this->goesBy($product->category_id, self::NOT_PARTS) => 'component',
            default => 'other',
        })->unique()->all();

        return array_values(array_intersect(self::SORTS, $held));
    }

    /**
     * @param  Collection<int, int>  $ids
     * @return list<string> of the keys of PARTS, those held
     */
    public function parts(Collection $ids): array
    {
        $categories = $this->among($ids)->pluck('category_id')->unique();

        return array_keys(array_filter(self::PARTS, fn (array $names): bool => $categories->contains(fn (?int $id): bool => $this->goesBy($id, $names))));
    }

    /** Whether a category typed as parts holds what is called one. */
    public function arePartsOn(Category $category): bool
    {
        return ! $this->goesBy($category->id, self::NOT_PARTS);
    }

    /** @param  list<string>  $names */
    private function goesBy(?int $category, array $names): bool
    {
        return array_intersect($names, $this->names[$category] ?? []) !== [];
    }

    /** @return Collection<int, Product> */
    private function among(?Collection $ids): Collection
    {
        return $ids === null ? $this->products : $this->products->whereIn('id', $ids);
    }
}
