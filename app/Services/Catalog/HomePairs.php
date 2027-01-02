<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * A new offer and a used one that are alike, side by side on the start page (decision of 2026-12-28): what a buyer saves by
 * buying used, said by two real prices and by nothing else. Alike means the same goods (decision of 2026-12-30): what the
 * form of the kind marks as required is carried by both and falls into the same cell of the filter, or into two that are one
 * thing spelled in two ways (`PlainPart::same()`), and as many pieces are sold as either (`PieceCount`). Any other main
 * characteristic is a detail a card may lack: carried by both it has to be the same too, carried by one alone it neither
 * parts the two nor is named. Until then one card less filled than its neighbour, silent of its CAS latency, lost the catalog
 * its only pair of a new and a used one. A form that marks nothing as required asks for all of it, as either states it.
 * Two parts of one maker under two part numbers are never the same goods, whatever their cards say or leave out: the maker
 * tells them apart (`OfferCells::partedByMaker()`). A pair is there to tell a buyer something: the offer that is not new, or the more
 * used of the two, costs less in the prices as they are shown (`ShownPrice`, decision of 2026-12-31), or it is no pair for the
 * page. Nor is it one when the shelf holds a better offer than the pair tells of (`outdone()`). An opened box stands for either
 * side only while the catalog has no such pair of a new and a used one. Memory for servers makes no pair: the page says beside its doors that it fits no ordinary computer.
 */
final class HomePairs
{
    private const int MOST = 3;

    /** As many of the equal characteristics as a pair names. */
    private const int NAMED = 4;

    /** The characteristics that tell memory for servers: its format, else the word «registered» where the format is not named. */
    private const array FORMATS = ['module_type', 'buffered'];

    /** The conditions a pair is made of, the newest first. */
    private const array NEWEST_FIRST = ['new', 'open_box', 'used'];

    /** What the page shows of an offer. Its price is the ordinary one: a group's own beside it would compare two things. */
    private const array SHOWN = ['id', 'url', 'title', 'translations', 'condition', 'currency', 'image', 'image_set'];

    /**
     * @param  Collection<int, int>  $categories  product id => its category
     * @param  Collection<int, array{id: int, product_id: int, condition: string, price: float, currency: string, sellable: bool}>  $offers
     */
    public function __construct(private readonly Collection $categories, private readonly Collection $offers, private readonly OfferCells $cells,
        private readonly ProductCardPayload $cards, private readonly HomeGoods $goods) {}

    /**
     * @return list<array{kind: ?string, same: list<array<string, mixed>>, offers: list<array<string, mixed>>}> the page's own word
     *                                                                                                          for the kind, by which the scene finds its figure; the newer offer first
     */
    public function payload(): array
    {
        $pairs = $this->alike([['new', 'used']]);
        $chosen = $this->chosen($pairs);
        if ($chosen === []) {
            $chosen = $this->chosen($this->alike([['new', 'open_box'], ['open_box', 'used']]));
        }

        return array_map(fn (array $pair): array => ['kind' => $this->goods->wordOfId($pair['category']), 'same' => $pair['same'], 'offers' => $pair['cards']], $chosen);
    }

    /**
     * Every pair of such conditions within a kind whose older offer costs less and which nothing outdoes, the most alike first, then the cheapest. How
     * much is saved plays no part in the order.
     *
     * @param  list<array{string, string}>  $sides
     * @return Collection<int, array{category: int, offers: array{array<string, mixed>, array<string, mixed>}, same: list<array<string, mixed>>, alike: int}>
     */
    private function alike(array $sides): Collection
    {
        $pairs = collect();
        $offered = $this->offers->reject(fn (array $offer): bool => collect(Arr::only($this->cells->of($offer['id']), self::FORMATS))
            ->contains(fn (array $value): bool => ModuleFormat::place($value['cell']) === ModuleFormat::SERVER));
        foreach ($offered->groupBy($this->kindOf(...)) as $category => $offers) {
            foreach ($sides as [$newer, $older]) {
                foreach ($offers->where('condition', $newer) as $first) {
                    foreach ($offers->where('condition', $older) as $second) {
                        $comparable = $first['currency'] === $second['currency'] && ShownPrice::whole($second['price']) < ShownPrice::whole($first['price']);
                        $same = $comparable ? $this->same((int) $category, $first['id'], $second['id']) : [];
                        if ($same !== []) {
                            $pairs->push(['category' => (int) $category, 'offers' => [$first, $second], 'same' => array_slice($same, 0, self::NAMED), 'alike' => count($same)]);
                        }
                    }
                }
            }
        }

        return $pairs->reject($this->outdone(...))->sortBy([['alike', 'desc'], fn (array $a, array $b): int => array_sum(array_column($a['offers'], 'price')) <=> array_sum(array_column($b['offers'], 'price')),
            fn (array $a, array $b): int => array_column($a['offers'], 'id') <=> array_column($b['offers'], 'id')])->values();
    }

    /** @param  array{product_id: int}  $offer */
    private function kindOf(array $offer): int
    {
        return (int) $this->categories[$offer['product_id']];
    }

    /**
     * Whether the pair tells of a larger saving than the shelf holds: the goods of its older offer are sold in a newer condition
     * for no more than that offer, or in the condition of its newer offer for less than that one.
     *
     * @param  array{category: int, offers: array{array<string, mixed>, array<string, mixed>}}  $pair
     */
    private function outdone(array $pair): bool
    {
        [$first, $older] = $pair['offers'];
        $least = ShownPrice::whole($older['price']);
        $asked = ShownPrice::whole($first['price']);
        $newer = array_slice(self::NEWEST_FIRST, 0, (int) array_search($older['condition'], self::NEWEST_FIRST, true));

        return $this->offers->contains(fn (array $offer): bool => $offer['sellable'] && in_array($offer['condition'], $newer, true)
            && $offer['currency'] === $older['currency'] && ShownPrice::whole($offer['price']) <= ($offer['condition'] === $first['condition'] ? $asked - 1 : $least)
            && $this->kindOf($offer) === $pair['category'] && $this->same($pair['category'], $offer['id'], $older['id']) !== []);
    }

    /**
     * What both offers carry, when all of it is equal; nothing when the maker tells them apart, when one characteristic
     * differs, when a required one is missing (of a form that requires none, when one is stated by one of them alone), or when
     * both state so few (under half of the form) that nobody knows whether they are alike. Two modules of 16 GB are no one
     * module of 32 GB, though the filter has one row for both. What is spelled in two ways is named by the shorter one.
     *
     * @return list<array<string, mixed>>
     */
    private function same(int $category, int $first, int $second): array
    {
        if ($this->cells->pieces($first) !== $this->cells->pieces($second) || $this->cells->partedByMaker($first, $second)) {
            return [];
        }
        $form = $this->cells->form($category);
        $required = array_filter($form, fn (object $definition): bool => (bool) $definition->is_required);
        [$one, $other] = [$this->cells->of($first), $this->cells->of($second)];
        $same = [];
        foreach ($form as $key => $definition) {
            if (! isset($one[$key], $other[$key])) {
                if ($required === [] ? isset($one[$key]) || isset($other[$key]) : isset($required[$key])) {
                    return [];
                }

                continue;
            }
            if (! PlainPart::same($key, $one[$key]['cell'], $other[$key]['cell'])) {
                return [];
            }
            $named = mb_strlen($other[$key]['label']) < mb_strlen($one[$key]['label']) ? $other[$key] : $one[$key];
            $same[] = ['key' => $key, 'label' => $definition->label, 'label_translations' => json_decode((string) $definition->translations, true) ?: [],
                'value' => $named['label'], 'translations' => $named['translations']];
        }

        return count($same) >= max(min(2, count($form)), (int) ceil(count($form) / 2)) ? $same : [];
    }

    /**
     * Up to three of them, both offers of each with a photo: a kind once while there are other kinds, a product once.
     *
     * @return list<array<string, mixed>>
     */
    private function chosen(Collection $pairs): array
    {
        $products = Product::query()->visibleInCatalog()->with(ProductCardPayload::relations())
            ->whereIn('id', $pairs->flatMap(fn (array $pair): array => array_column($pair['offers'], 'product_id'))->unique()->values())->get()->keyBy('id');
        $chosen = [];
        $taken = [];
        $take = function (array $pair) use (&$chosen, &$taken, $products): bool {
            $ids = array_column($pair['offers'], 'product_id');
            if (count($chosen) === self::MOST || array_intersect($ids, $taken) !== []) {
                return false;
            }
            $cards = array_map(fn (array $offer): ?array => $this->card($products->get($offer['product_id']), $offer), $pair['offers']);
            if (in_array(null, $cards, true)) {
                return false;
            }
            $chosen[] = [...$pair, 'cards' => $cards];
            $taken = [...$taken, ...$ids];

            return true;
        };
        foreach ($pairs->groupBy('category') as $ofKind) {
            $ofKind->first($take);
        }
        $pairs->each(fn (array $pair): bool => $take($pair) || count($chosen) < self::MOST);

        return $chosen;
    }

    /**
     * @param  array{id: int, price: float}  $offer
     * @return array<string, mixed>|null null for an offer nobody can buy or without a photo
     */
    private function card(?Product $product, array $offer): ?array
    {
        $variant = $product?->variants->firstWhere('id', $offer['id']);
        if (! $variant instanceof ProductVariant || ! $variant->isSellable()) {
            return null;
        }
        $card = Arr::only($this->cards->for($product, $variant), self::SHOWN);

        return blank($card['image']) ? null : [...$card, 'price' => $offer['price']];
    }
}
