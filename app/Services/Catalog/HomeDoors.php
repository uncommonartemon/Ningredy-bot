<?php

namespace App\Services\Catalog;

use App\Models\Category;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * The start page's doors into the catalog by what a part is chosen by (decision of 2026-12-28): memory by where it goes and
 * its type, a drive by its size, a processor by its socket. A door is a set of ticked filters: it counts the products its
 * link lists and names the lowest price among their offers. One thing written in several ways is several cells of the filter
 * and one door that ticks them all: what the ways have in common is known by `PlainPart` and `ModuleFormat`.
 */
final class HomeDoors
{
    /**
     * What makes doors, by the keys of the dictionary: the only place that says it. A kind takes the first row whose
     * characteristics all stand in the main section of its form; a kind with none of them has no doors.
     */
    private const array CHOSEN_BY = [
        'memory' => ['module_type', 'memory_type'],
        'size' => ['form_factor'],
        'socket' => ['socket'],
    ];

    /** As many doors as the page shows: the largest. */
    private const int MOST = 8;

    /** Fewer products than this are left to the kind's own link. */
    private const int LEAST = 3;

    /**
     * @param  Collection<int, array{category: Category, count: int}>  $kinds  the kinds with nothing under them, as CategoryBoard names them
     * @param  Collection<int, array{id: int, product_id: int, price: float, currency: string}>  $offers
     * @param  Collection<int, int>  $categories  product id => its category
     */
    public function __construct(private readonly Collection $kinds, private readonly Collection $offers, private readonly Collection $categories,
        private readonly OfferCells $cells, private readonly HomeGoods $goods) {}

    /**
     * @return array{kinds: list<array<string, mixed>>, server: ?array{count: int, lowest: ?array{price: float, currency: string}, href: string}}
     */
    public function payload(): array
    {
        $server = null;
        $kinds = $this->kinds->map(function (array $entry) use (&$server): array {
            $category = $entry['category'];
            $form = $this->cells->form((int) $category->id);
            $by = collect(self::CHOSEN_BY)->search(fn (array $keys): bool => collect($keys)->every(fn (string $key): bool => (bool) ($form[$key]->is_filterable ?? false)));
            $doors = $by === false ? collect() : $this->doorsOf($category, self::CHOSEN_BY[$by]);
            // Server memory has an entry of its own beside the doors: it fits no computer the question is about.
            $doors = $doors->reject(fn (array $door): bool => $door['place'] === ModuleFormat::SERVER);
            $server ??= $by === 'memory' ? $this->serverMemory($category) : null;

            return ['category' => $category, 'count' => $entry['count'], 'by' => $by,
                'doors' => $doors->filter(fn (array $door): bool => $door['count'] >= self::LEAST)->sort($this->larger(...))->values()];
        })->filter(fn (array $kind): bool => $kind['doors']->isNotEmpty())->values();

        // Every kind keeps its largest door; the rest of the places go to the largest of all.
        $rest = $kinds->flatMap(fn (array $kind, int $index): Collection => $kind['doors']->slice(1)->map(fn (array $door, int $place): array => [...$door, 'kind' => $index]))
            ->sort($this->larger(...))->take(max(0, self::MOST - $kinds->count()))->countBy('kind');

        return [
            'kinds' => $kinds->take(self::MOST)->map(fn (array $kind, int $index): array => [
                ...CategoryWays::name($kind['category']),
                'word' => $this->goods->wordOf($kind['category']),
                'by' => $kind['by'],
                'count' => $kind['count'],
                'href' => $this->address($kind['category']),
                'doors' => $this->inOrder($kind['doors']->take(1 + ($rest[$index] ?? 0)))->map(fn (array $door): array => Arr::except($door, 'newest'))->values()->all(),
            ])->all(),
            'server' => $server,
        ];
    }

    /**
     * One door for every set of plain words the kind's offers carry; a value none of whose words is known is a door of its own.
     *
     * @param  list<string>  $keys
     * @return Collection<int, array<string, mixed>>
     */
    private function doorsOf(Category $category, array $keys): Collection
    {
        return $this->offersOf($category, $keys)
            ->groupBy(function (array $offer) use ($keys): string {
                $cells = $this->cells->of($offer['id']);

                return implode("\n", array_map(fn (string $key): string => $this->word($key, $cells[$key]['cell']) ?? '= '.$cells[$key]['cell'], $keys));
            })->map(function (Collection $offers) use ($category, $keys): array {
                $first = $this->cells->of($offers->first()['id']);
                $place = in_array('module_type', $keys, true) ? ModuleFormat::place($first['module_type']['cell']) : null;

                return [
                    'place' => $place,
                    // What the door is named by: the last characteristic, after the format where its place is not known. A plain
                    // word is one in every language; what has none is named as the catalog writes it.
                    'values' => array_map(fn (string $key): array => ($word = PlainPart::word($key, $first[$key]['cell'])) === null
                        ? Arr::only($first[$key], ['label', 'translations']) : ['label' => $word, 'translations' => []],
                        $place === null ? $keys : array_values(array_diff($keys, ['module_type']))),
                    'newest' => $offers->max('product_id'),
                    ...$this->door($category, $offers, $keys),
                ];
            })->values();
    }

    private function word(string $key, string $cell): ?string
    {
        return $key === 'module_type' ? ModuleFormat::place($cell) : PlainPart::word($key, $cell);
    }

    /** The larger door first; of two equal ones the one with the newest product, so that which has a place does not hang on the order they are read in. */
    private function larger(array $a, array $b): int
    {
        return [$b['count'], $b['newest']] <=> [$a['count'], $a['newest']];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $offers
     * @param  list<string>  $keys  what is ticked: the cells these offers carry
     * @return array{count: int, lowest: ?array{price: float, currency: string}, href: string}
     */
    private function door(Category $category, Collection $offers, array $keys): array
    {
        $ticked = array_map(fn (string $key): array => $offers->map(fn (array $offer): string => $this->cells->of($offer['id'])[$key]['cell'])
            ->unique()->sort()->values()->all(), array_combine($keys, $keys));

        return ['count' => $offers->pluck('product_id')->unique()->count(), 'lowest' => OfferFacts::lowest($offers), 'href' => $this->address($category, $ticked)];
    }

    /** @return array<string, mixed>|null all the memory for servers, whatever its type; null while there is no RDIMM, the word the page says of it */
    private function serverMemory(Category $category): ?array
    {
        $offers = $this->offersOf($category, ['module_type'])
            ->filter(fn (array $offer): bool => ModuleFormat::place($this->cells->of($offer['id'])['module_type']['cell']) === ModuleFormat::SERVER);

        return ! $offers->contains(fn (array $offer): bool => ModuleFormat::isRegistered($this->cells->of($offer['id'])['module_type']['cell']))
            ? null : $this->door($category, $offers, ['module_type']);
    }

    /**
     * The kind's offers that carry all these characteristics.
     *
     * @param  list<string>  $keys
     * @return Collection<int, array<string, mixed>>
     */
    private function offersOf(Category $category, array $keys): Collection
    {
        return $this->offers->filter(fn (array $offer): bool => (int) $this->categories[$offer['product_id']] === (int) $category->id
            && Arr::has($this->cells->of($offer['id']), $keys));
    }

    /** Memory by the computer it goes into, then by its type; the others stay as they come, the largest first. */
    private function inOrder(Collection $doors): Collection
    {
        $order = array_flip(ModuleFormat::places());

        return $doors->sort(fn (array $a, array $b): int => $a['place'] === null && $b['place'] === null ? 0
            : (($order[$a['place']] ?? PHP_INT_MAX) <=> ($order[$b['place']] ?? PHP_INT_MAX) ?: strnatcasecmp($a['values'][0]['label'], $b['values'][0]['label'])));
    }

    /** @param  array<string, list<string>>  $ticked */
    private function address(Category $category, array $ticked = []): string
    {
        return '/catalog?'.Arr::query(array_filter(['category' => (string) $category->slug, 'attributes' => $ticked]));
    }
}
