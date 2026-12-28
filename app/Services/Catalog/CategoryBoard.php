<?php

namespace App\Services\Catalog;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;

/**
 * The categories as a visitor asks for them (decision of 2026-12-23): one list for the menu in the header of every page
 * and for the first screen of the start page. It names the things themselves - memory, processors, laptops - and not the
 * shelves they stand on: a category gives way to the kinds under it, and stays after them as the way to all of them
 * together when they do not hold everything it holds, or when there are several of them. Every entry opens the catalog
 * at exactly what it counted. Nothing here is written by hand; a category without products is not named.
 */
final class CategoryBoard
{
    /**
     * @param  Collection<int, array{product_id: int, price: float, currency: string}>|null  $offers  what the storefront
     *                                                                                                offers of the visible products, when the page has read it already
     */
    public function __construct(private readonly CategoryWays $ways, private readonly Collection $visible, private readonly ?Collection $offers = null) {}

    /** The board of the catalog as it is now, read once. */
    public static function read(): self
    {
        $visible = Product::query()->visibleInCatalog()->get(['id', 'category_id']);

        return new self(new CategoryWays(CategoryWays::activeCategories(), $visible->countBy('category_id')), $visible);
    }

    /**
     * What the header of every page carries: the kinds, and how many products the whole catalog holds.
     *
     * @return array{products: int, kinds: list<array<string, mixed>>}
     */
    public static function forHeader(): array
    {
        $board = self::read();

        return ['products' => $board->visible->count(), 'kinds' => $board->entries()];
    }

    /**
     * @return list<array{name: string, slug: string, translations: array<string, string>, icons: list<string>, count: int, lowest: ?array{price: float, currency: string}}>
     */
    public function entries(): array
    {
        $cheapest = $this->cheapest();

        return $this->kinds($this->ways->withProducts(null))->map(fn (array $entry): array => [
            ...CategoryWays::name($entry['category']),
            'icons' => $this->ways->icons($entry['category']),
            'count' => $entry['count'],
            'lowest' => self::lowest($cheapest->only($this->productsOf($entry['category']))),
        ])->values()->all();
    }

    /**
     * The visible products behind every entry of the board, in the board's order.
     *
     * @return array<string, list<int>> the kind's address => its products
     */
    public function products(): array
    {
        return $this->kinds($this->ways->withProducts(null))
            ->mapWithKeys(fn (array $entry): array => [(string) $entry['category']->slug => $this->productsOf($entry['category'])])->all();
    }

    /**
     * The kinds with the most products, the largest first. A shelf with kinds on it is not one of them: beside them it
     * would name the same goods twice.
     *
     * @return Collection<int, Category>
     */
    public function largest(int $limit): Collection
    {
        return $this->kinds($this->ways->withProducts(null))
            ->filter(fn (array $entry): bool => $this->ways->withProducts($entry['category'])->isEmpty())
            ->sortByDesc('count')->take($limit)->pluck('category')->values();
    }

    /**
     * The visible products under a category, the kinds under it included.
     *
     * @return list<int>
     */
    public function productsOf(Category $category): array
    {
        return $this->visible->whereIn('category_id', $this->ways->treeIds($category))->pluck('id')->map(fn (mixed $id): int => (int) $id)->values()->all();
    }

    /**
     * Each category of a level replaced by the kinds under it, and followed by itself where it leads to more than any of
     * them: with several kinds, or with products of its own. A category whose one kind holds all of it is not named.
     *
     * @param  Collection<int, array{category: Category, count: int}>  $level
     * @return Collection<int, array{category: Category, count: int}>
     */
    private function kinds(Collection $level): Collection
    {
        return $level->flatMap(function (array $entry): Collection {
            $below = $this->ways->withProducts($entry['category']);
            if ($below->isEmpty()) {
                return collect([$entry]);
            }
            $kinds = $this->kinds($below);

            return $below->count() === 1 && $below->first()['count'] === $entry['count'] ? $kinds : $kinds->push($entry);
        })->values();
    }

    /** @return Collection<int, array{price: float, currency: string, mixed: bool}> product id => its cheapest offer */
    private function cheapest(): Collection
    {
        $offers = $this->offers ?? ProductVariant::query()->offered()->whereIn('product_id', $this->visible->pluck('id'))
            ->get(['product_id', 'price', 'currency'])->toBase()->map(fn (ProductVariant $variant): array => [
                'product_id' => (int) $variant->product_id, 'price' => (float) $variant->price, 'currency' => $variant->currency ?: 'CZK']);

        return $offers->groupBy('product_id')->map(fn (Collection $rows): array => [
            'price' => (float) $rows->min('price'), 'currency' => (string) $rows->first()['currency'], 'mixed' => $rows->pluck('currency')->unique()->count() > 1]);
    }

    /**
     * Prices in more than one currency cannot be compared, so they give none.
     *
     * @param  Collection<int, array{price: float, currency: string, mixed: bool}>  $cheapest
     * @return array{price: float, currency: string}|null
     */
    private static function lowest(Collection $cheapest): ?array
    {
        if ($cheapest->isEmpty() || $cheapest->contains('mixed', true) || $cheapest->pluck('currency')->unique()->count() !== 1) {
            return null;
        }

        return ['price' => (float) $cheapest->min('price'), 'currency' => (string) $cheapest->first()['currency']];
    }
}
