<?php

namespace App\Services\Catalog;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Everything the storefront's start page shows, read from the catalog as it is now: three products of
 * every kind for the first screen, the products it shows for the whole catalog (the shop's showcase first,
 * then what came last), and below it the answers to a buyer's questions (decision of 2026-12-28): the doors by what a
 * part is chosen by, a new offer beside a used one, the conditions and the price ranges.
 * Nothing here is written by hand; an empty catalog gives empty lists, not invented ones.
 */
class StorefrontHome
{
    private const ARRIVALS = 12;

    private const BRANDS = 16;

    /** What the start page shows of a product, on its stage and on its tape: enough to know it and to open it. */
    private const PICK = ['id', 'url', 'title', 'translations', 'brand', 'price', 'price_from', 'currency', 'own_price', 'stock_status', 'image', 'image_set', 'condition'];

    private ?CategoryBoard $board = null;

    private ?HomeGoods $goods = null;

    public function __construct(private readonly ProductCardPayload $cards) {}

    /**
     * The kinds with the most products, for the page's title and description: read by payload(), which is asked first.
     *
     * @return Collection<int, array{category: Category, word: ?string}> with the key of the page's own word for the kind
     */
    public function largestKinds(int $limit): Collection
    {
        return $this->board?->bySize()->take($limit)->map(fn (array $kind): array => ['category' => $kind['category'], 'word' => $this->goods?->wordOf($kind['category'])]) ?? collect();
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $visible = Product::query()->visibleInCatalog()
            ->get(['id', 'category_id', 'brand_id', 'product_type']);
        // What the catalog offers (decision of 2026-12-14): a sold-out offer beside others on sale is neither counted nor
        // priced. Every offer has a price (decision of 2026-12-19).
        $configurations = OfferFacts::offers($visible->pluck('id'));
        $ways = new CategoryWays(CategoryWays::activeCategories(), $visible->countBy('category_id'));
        $this->board = new CategoryBoard($ways, $visible, $configurations);
        $this->goods = new HomeGoods($ways, $visible);
        $chosen = $this->chosen();
        $categories = $visible->pluck('category_id', 'id');
        $cells = new OfferCells($categories, $configurations);

        return [
            // The first three with a photo stand on the first screen's stage for the whole catalog (decision of 2026-12-24):
            // the shop's choice, then the newest. Those without a photo come last, so that the stage is empty only
            // when the shop has no photos; the tape beside the page names them all.
            'arrivals' => $this->rowsOf($chosen->concat($this->cardQuery()->whereNotIn('id', $chosen->pluck('id'))
                ->withExists(['media as pictured' => fn (Builder $media) => $this->catalogImages($media)])->orderByDesc('pictured')
                ->orderByDesc('published_at')->orderByDesc('id')->limit(self::ARRIVALS)->get())->take(self::ARRIVALS)),
            // The page names goods and conditions only from these three lists.
            'goods' => $this->goods->sorts(),
            'words' => $this->largestKinds(StorefrontHead::KINDS)->pluck('word')->filter()->unique()->values()->all(),
            'conditions' => $this->conditions($configurations),
            'doors' => (new HomeDoors($this->board->bySize(), $configurations, $categories, $cells, $this->goods))->payload(),
            'pairs' => (new HomePairs($categories, $configurations, $cells, $this->cards, $this->goods))->payload(),
            'picks' => $this->picks($this->board->products(), $configurations),
            'brands' => $this->brands($visible),
            'budgets' => $this->budgets($configurations->groupBy('product_id')),
            'stats' => [
                'products' => $visible->count(),
                // As the catalog's filter counts «in stock»: a word with no unit behind it does not make a product one of them.
                'in_stock' => ProductVariant::query()->sellable()->where('stock_status', ProductVariant::IN_STOCK)
                    ->whereIn('product_id', $visible->pluck('id'))->distinct()->count('product_id'),
                'lowest' => OfferFacts::lowest($configurations),
            ],
        ];
    }

    private function cardQuery(): Builder
    {
        // Chosen and written as the catalog's cards are: the cheapest offer, «from» when there are more prices.
        return Product::query()->visibleInCatalog()->with(ProductCardPayload::relations());
    }

    private function catalogImages($query)
    {
        return OfferPhotos::shown($query);
    }

    /**
     * The showcase picked in the admin, in its order: only products the catalog shows and that
     * have a photo, because a place on the first screen's stage without its photo says nothing.
     *
     * @return Collection<int, Product>
     */
    private function chosen(): Collection
    {
        $ids = StorefrontShowcase::ids();
        if ($ids === []) {
            return collect();
        }
        $order = array_flip($ids);

        return $this->cardQuery()->whereIn('id', $ids)
            ->whereHas('media', fn (Builder $media) => $this->catalogImages($media))->get()
            ->sortBy(fn (Product $product): int => $order[$product->id])->values();
    }

    /**
     * The products as the page shows them, each with its first offer, the cheapest: the catalog's own cards without what
     * only a card of the catalog shows. The characteristics alone were a third of the page.
     *
     * @return list<array<string, mixed>>
     */
    private function rowsOf(Collection $products): array
    {
        return $products->map(fn (Product $product): array => Arr::only($this->cards->for($product, $product->variants->first()), self::PICK))->values()->all();
    }

    /**
     * The conditions the offers are in, each with the products the catalog lists for it, their lowest price, the way to
     * them, and what the shop says the condition means here - only when the shop wrote it.
     *
     * @param  Collection<int, array{product_id: int, condition: string, price: float, currency: string}>  $configurations
     * @return list<array{key: string, count: int, lowest: ?array{price: float, currency: string}, href: string, meaning: array<string, string>|null}>
     */
    private function conditions(Collection $configurations): array
    {
        $notes = BuyerNotes::forStorefront()['conditions'];

        return array_map(fn (array $condition): array => [...$condition,
            'lowest' => OfferFacts::lowest($configurations->where('condition', $condition['key'])),
            'href' => '/catalog?'.Arr::query(['condition' => [$condition['key']]]),
            'meaning' => ($notes[$condition['key']] ?? []) ?: null], OfferFacts::conditions($configurations));
    }

    /**
     * Up to three real products of every kind the board names, for the stage of the first screen (decision of
     * 2026-12-23): the cheapest, the one in the middle and the dearest, by the price the catalog sorts by. Together they
     * say what a kind costs here. A row without a photo says nothing, so only products with one are taken. Read for
     * all the kinds together, however many there are.
     *
     * @param  array<string, list<int>>  $kinds  the kind's address => its products
     * @param  Collection<int, array{product_id: int, condition: string, price: float, currency: string}>  $configurations
     * @return array<string, list<array<string, mixed>>>
     */
    private function picks(array $kinds, Collection $configurations): array
    {
        $prices = $configurations->groupBy('product_id')->map(fn (Collection $rows): float => (float) $rows->min('price'));
        // Whether a card has a photo is known only by its own offer: photos of another colour do not show it (OfferPhotos).
        // So it is asked before the three are chosen; asked afterwards, a kind with photos could be left with an empty stage.
        $pictured = Product::query()->whereIn('id', $prices->keys())->select('id')->with([
            'variants' => fn ($query) => $query->offered()->select(['id', 'product_id', 'color'])->cheapestFirst(),
            'media' => fn ($query) => $this->catalogImages($query)->select(['id', 'product_id', 'product_variant_id', 'disk', 'path', 'url']),
        ])->get()->filter(fn (Product $product): bool => filled($this->cards->imageUrl($product, $product->variants->first())))->pluck('id')->flip();
        $chosen = array_map(function (array $products) use ($prices, $pictured): array {
            $ranked = collect($products)->filter(fn (int $id): bool => $pictured->has($id) && $prices->has($id))
                ->sortBy([fn (int $a, int $b): int => $prices[$a] <=> $prices[$b], fn (int $a, int $b): int => $a <=> $b])->values();
            $last = $ranked->count() - 1;

            return $last < 0 ? [] : $ranked->only([0, intdiv($last, 2), $last])->values()->all();
        }, $kinds);
        $products = $this->cardQuery()->whereIn('id', collect($chosen)->flatten()->unique()->values())->get();
        $cards = collect($this->rowsOf($products))->keyBy('id');

        return array_map(fn (array $ids): array => array_values(array_filter(array_map(fn (int $id): ?array => $cards->get($id), $ids))), $chosen);
    }

    /** @return list<array{name: string, count: int}> */
    private function brands(Collection $visible): array
    {
        $counts = $visible->pluck('brand_id')->filter()->countBy();
        if ($counts->isEmpty()) {
            return [];
        }

        return Brand::query()->whereIn('id', $counts->keys())->get(['id', 'name'])
            ->map(fn (Brand $brand): array => ['name' => $brand->name, 'count' => (int) $counts[$brand->id]])
            ->sortBy([['count', 'desc'], ['name', 'asc']])->take(self::BRANDS)->values()->all();
    }

    /**
     * Three price ranges cut at the thirds of the shop's own prices, rounded to plain numbers. They use the ordinary price,
     * which the catalog's price filter uses too, so a range opens exactly the products it counted. The filter takes in both
     * ends of a range, so no offer may cost exactly what a border says: it would stand in two ranges (decision of
     * 2026-12-28). Prices in more than one currency give none.
     *
     * @param  Collection<int, Collection<int, array{price: float, currency: string}>>  $prices  product id => its priced configurations
     * @return array{currency: string, ranges: list<array{min: ?int, max: ?int, href: string, count: int}>}|null
     */
    private function budgets(Collection $prices): ?array
    {
        $all = $prices->flatten(1);
        if ($all->pluck('currency')->unique()->count() !== 1) {
            return null;
        }
        $lowest = $prices->map(fn (Collection $rows): float => $rows->min('price'))->sort()->values();
        if ($lowest->count() < 6) {
            return null;
        }
        $first = $this->border($lowest[intdiv($lowest->count(), 3)], $all->pluck('price'));
        $second = $this->border($lowest[intdiv($lowest->count() * 2, 3)], $all->pluck('price'));
        if ($first === null || $second === null || $first >= $second) {
            return null;
        }
        $ranges = collect([[null, $first], [$first, $second], [$second, null]])->map(fn (array $range): array => [
            'min' => $range[0], 'max' => $range[1],
            'href' => '/catalog?'.Arr::query(array_filter(['min_price' => $range[0], 'max_price' => $range[1]])),
            'count' => $prices->filter(fn (Collection $rows): bool => $rows->contains(fn (array $row): bool => ($range[0] === null || $row['price'] > $range[0])
                && ($range[1] === null || $row['price'] < $range[1])))->count(),
        ]);
        if ($ranges->contains('count', 0)) {
            return null;
        }

        return ['currency' => $all->first()['currency'], 'ranges' => $ranges->all()];
    }

    /**
     * The plain number nearest to a price that no offer costs: 23 456 → 23 000, 1 234 → 1 200, two significant digits.
     *
     * @param  Collection<int, float>  $prices
     */
    private function border(float $price, Collection $prices): ?int
    {
        $step = 10 ** max(0, strlen((string) (int) $price) - 2);
        $plain = (int) (round($price / $step) * $step);
        foreach (range(0, 9) as $away) {
            foreach ([$plain + $away * $step, $plain - $away * $step] as $border) {
                if ($border > 0 && ! $prices->contains(fn (float $taken): bool => $taken === (float) $border)) {
                    return $border;
                }
            }
        }

        return null;
    }
}
