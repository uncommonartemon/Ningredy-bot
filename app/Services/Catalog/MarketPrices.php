<?php

namespace App\Services\Catalog;

use App\Ai\Agents\MarketPriceAgent;
use App\Ai\Tools\AddProductSpecifications;
use App\Services\Products\ProductImageResolver;
use App\Services\Products\ProductSourcePriority;
use App\Services\Products\PublishedPrice;
use App\Services\ProductSearch\Catalogs\ReferenceSites;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What others ask for a thing today (decision of 2026-12-22). `MarketPriceAgent` finds the offers, and the server opens each
 * page and takes the price the page itself publishes (`PublishedPrice`): a number only the model saw is kept and marked as
 * unchecked. The range and the middle are counted here, in the shop's currency and with VAT, as shops show prices to
 * people; the same without VAT stands beside them.
 */
final class MarketPrices
{
    /** The Czech basic rate of VAT: computers, parts and accessories are sold at it. */
    public const int VAT_PERCENT = 21;

    public function __construct(
        private readonly ProductImageResolver $pages,
        private readonly ProductSourcePriority $sources,
        private readonly ReferenceSites $references,
    ) {}

    /**
     * @param  array<array-key, mixed>  $found  the offers as the agent returned them
     * @return array{market: array<string, array<string, mixed>>, comparisons: list<array<string, mixed>>, offers: list<array<string, mixed>>, other_currencies: list<array<string, mixed>>}
     */
    public function of(array $found): array
    {
        $rows = collect($found)
            ->filter(fn (mixed $row): bool => is_array($row) && preg_match('#^https?://[^/]+#i', (string) ($row['url'] ?? '')) === 1
                && ! $this->sources->isBlockedUrl((string) $row['url']))
            ->unique(fn (array $row): string => Str::lower((string) preg_replace('~^https?://(?:www\.)?|#.*$|/+$~i', '', (string) $row['url'])))
            ->take(MarketPriceAgent::OFFERS)->values();
        $pages = $this->pages->pages($rows->pluck('url')->reject(fn (string $url): bool => $this->references->personOnlyHosts([['url' => $url]]) !== [])->all());
        $offers = $rows->map(fn (array $row): ?array => $this->offer($row, $pages[$row['url']] ?? null))->filter()->sortBy('price')->values();
        [$ours, $others] = $offers->partition(fn (array $offer): bool => $offer['currency'] === ShopCurrency::CODE);
        [$comparisons, $single] = $ours->partition(fn (array $offer): bool => isset($offer['price_to']));

        return [
            // An offer nobody can buy says little about today's price: it is listed, not counted.
            'market' => $single->where('sold_out', false)->groupBy(fn (array $offer): string => $offer['condition'] === 'new' ? 'new' : 'second_hand')
                ->map(fn (Collection $group): array => self::spread($group->pluck('price')))->all(),
            'comparisons' => $comparisons->values()->all(),
            'offers' => $single->values()->all(),
            'other_currencies' => $others->values()->all(),
        ];
    }

    /** The price a shop shows, without its VAT. */
    public static function withoutVat(float $price): int
    {
        return (int) round($price / (1 + self::VAT_PERCENT / 100));
    }

    /**
     * @param  Collection<int, int|float>  $prices
     * @return array{offers: int, lowest: int, middle: int, highest: int, without_vat: array{lowest: int, middle: int, highest: int}}
     */
    private static function spread(Collection $prices): array
    {
        $spread = ['lowest' => (float) $prices->min(), 'middle' => (float) $prices->median(), 'highest' => (float) $prices->max()];

        return ['offers' => $prices->count(), ...array_map(fn (float $price): int => (int) round($price), $spread),
            'without_vat' => array_map(self::withoutVat(...), $spread)];
    }

    /**
     * One offer with the price its page publishes, or null when nobody saw a price.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function offer(array $row, ?string $html): ?array
    {
        $url = (string) $row['url'];
        $currency = strtoupper(trim((string) ($row['currency'] ?? '')));
        $seen = is_numeric($row['price'] ?? null) && $row['price'] > 0 ? (float) $row['price'] : null;
        $published = $html === null ? null : PublishedPrice::fromHtml($html, $url);
        // Seen in crowns, published in euro: the page's data are for another country's visitor. And a shop that no longer
        // has a thing may lead its address to another one, whose price is not the answer.
        if ($published !== null && (($seen !== null && $published['currency'] !== $currency) || ! self::named((string) ($row['title'] ?? ''), $published['name']))) {
            $published = null;
        }
        // The tax of our country: a price in another currency is listed as it was seen.
        $withVat = ($published['currency'] ?? $currency) === ShopCurrency::CODE ? 1 + self::VAT_PERCENT / 100 : 1;
        if ($seen !== null && ($row['vat_included'] ?? null) === false) {
            $seen *= $withVat;
        }
        $comparison = ($row['kind'] ?? null) === 'comparison';
        $range = null;
        if ($published !== null) {
            $factor = $published['vat_included'] === false ? $withVat : 1;
            [$low, $high] = [$published['low'] * $factor, $published['high'] * $factor];
            // The data of some shops hold the price without VAT while the page shows it with the tax.
            $taxed = $seen !== null && $published['vat_included'] === null && abs($seen / $withVat - $low) <= max(1, $low / 100);
            $range = $comparison ? [$low, $high, $published['offers']] : null;
            // A shop's page with several prices sells several sizes: which of them is this one, only the search can say.
            [$price, $checked] = match (true) {
                $comparison => [$low, true],
                $low < $high => [$seen, $seen !== null && $seen >= $low && $seen <= $high],
                default => [$taxed ? $seen : $low, true],
            };
        } else {
            $price = $seen;
            $checked = $seen !== null && $html !== null && self::stands((float) $row['price'], $html);
            $range = $comparison && $seen !== null ? [$seen, max($seen, (float) ($row['price_to'] ?? 0)), null] : null;
        }
        if ($price === null) {
            return null;
        }
        $condition = in_array($published['condition'] ?? null, ['used', 'refurbished'], true) ? $published['condition'] : (string) ($row['condition'] ?? 'new');

        return [
            'shop' => (string) preg_replace('/^www\./', '', Str::lower((string) parse_url($url, PHP_URL_HOST))),
            'title' => Str::limit($published['name'] ?? (string) ($row['title'] ?? ''), 140, '…'),
            'price' => (int) round($price),
            ...($range === null ? [] : ['price_to' => (int) round($range[1]), 'offers' => $range[2]]),
            'currency' => $published['currency'] ?? $currency,
            'condition' => $condition,
            'sold_out' => $published['sold_out'] ?? (bool) ($row['sold_out'] ?? false),
            'checked' => $checked,
            'url' => $url,
        ];
    }

    /** The page speaks of the thing that was found: two words or numbers of their names are the same («RAM 16GB», «Paměť RAM 16 GB»). */
    private static function named(string $found, ?string $published): bool
    {
        $words = fn (string $name): array => array_unique(preg_split('/[^\p{L}\p{N}]+|(?<=\p{L})(?=\p{N})|(?<=\p{N})(?=\p{L})/u', Str::lower(Str::ascii($name)), -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return $published === null || count(array_intersect($words($found), $words($published))) >= 2;
    }

    /** The page shows this number to its reader: what stands in its scripts and styles is not shown. */
    private static function stands(float $price, string $html): bool
    {
        $text = strip_tags(str_replace('<', ' <', (string) preg_replace('#<(script|style|noscript)\b(?:[^<]++|<(?!/\1>))*+</\1>#i', ' ', $html)));

        return AddProductSpecifications::numbersStandIn((string) $price, html_entity_decode($text, ENT_QUOTES | ENT_HTML5));
    }
}
