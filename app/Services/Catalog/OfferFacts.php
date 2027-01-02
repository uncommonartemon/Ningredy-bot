<?php

namespace App\Services\Catalog;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Products\ProductCondition;
use Illuminate\Support\Collection;

/**
 * What a group of offers says of itself, read from the offers and from nothing else: which conditions it holds, from
 * what price, how many products. A page that names conditions names these: a condition no offer on the
 * site is in is not a word of the page, and it is back by itself with the first such offer.
 */
final class OfferFacts
{
    /**
     * The offers of these products as the storefront sells them: a sold-out one beside others on sale is not among them.
     *
     * @param  mixed  $products  ids, or a query that gives them
     * @return Collection<int, array{id: int, product_id: int, condition: string, price: float, currency: string, sellable: bool, mpn: ?string}>
     */
    public static function offers(mixed $products): Collection
    {
        return ProductVariant::query()->offered()->whereIn('product_id', $products)
            ->get(['id', 'product_id', 'condition', 'price', 'currency', 'is_active', 'stock_status', 'quantity', 'mpn'])->toBase()
            ->map(fn (ProductVariant $variant): array => ['id' => (int) $variant->id, 'product_id' => (int) $variant->product_id,
                'condition' => (string) $variant->condition, 'price' => (float) $variant->price,
                'currency' => $variant->currency ?: 'CZK', 'sellable' => $variant->isSellable(), 'mpn' => $variant->mpn]);
    }

    /**
     * The conditions held, in the catalog's own order, each with the number of products the catalog's filter lists for it.
     *
     * @param  Collection<int, array{product_id: int, condition: string}>  $offers
     * @return list<array{key: string, count: int}>
     */
    public static function conditions(Collection $offers): array
    {
        $held = $offers->groupBy('condition')->map(fn (Collection $rows): int => $rows->pluck('product_id')->unique()->count());

        return collect(ProductCondition::VALUES)->filter(fn (string $key): bool => $held->has($key))
            ->map(fn (string $key): array => ['key' => $key, 'count' => $held[$key]])->values()->all();
    }

    /**
     * The lowest ordinary price among the offers: the price the catalog filters and sorts by. What is sold out and shown on
     * purpose is counted where a link lists it, but «from» is said only of what can be bought (decision of 2026-12-28).
     * Prices in more than one currency cannot be compared, so they give none.
     *
     * @param  Collection<int, array{price: float, currency: string, sellable: bool}>  $offers
     * @return array{price: float, currency: string}|null
     */
    public static function lowest(Collection $offers): ?array
    {
        $offers = $offers->where('sellable', true);
        if ($offers->isEmpty() || $offers->pluck('currency')->unique()->count() !== 1) {
            return null;
        }

        return ['price' => (float) $offers->min('price'), 'currency' => $offers->first()['currency']];
    }

    /**
     * What a category's page holds, with the kinds under it, or the whole catalog for null.
     *
     * @return array{products: int, lowest: array{price: float, currency: string}|null, conditions: list<array{key: string, count: int}>}
     */
    public static function of(?Category $category): array
    {
        $offers = self::offers(Product::query()->visibleInCatalog()
            ->when($category, fn ($query) => $query->whereIn('category_id', Category::treeIdsBySlug((string) $category->slug)))->select('id'));

        return ['products' => $offers->pluck('product_id')->unique()->count(), 'lowest' => self::lowest($offers), 'conditions' => self::conditions($offers)];
    }
}
