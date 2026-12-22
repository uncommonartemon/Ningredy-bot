<?php

namespace App\Services\Products;

use App\Services\Catalog\ShopCurrency;
use DOMXPath;

/**
 * The price a page publishes for its own product (decision of 2026-12-22). Shops and price comparisons write it into the
 * page for search engines: schema.org `Offer` and `AggregateOffer`, in ld+json or microdata (Google's «Merchant listing»
 * structured data), some of them as Open Graph's `product:price` tags. A plain request reads it, and no model takes part.
 */
final class PublishedPrice
{
    /** A price that is not what one pays today: the crossed-out one, the maker's list price. */
    private const array NOT_PAID = ['strikethroughprice', 'listprice', 'msrp', 'srp', 'invoiceprice'];

    private const array SOLD_OUT = ['outofstock', 'soldout', 'discontinued'];

    private const array CONDITIONS = ['newcondition' => 'new', 'usedcondition' => 'used', 'damagedcondition' => 'used', 'refurbishedcondition' => 'refurbished'];

    /**
     * @return array{low: float, high: float, offers: int, currency: string, vat_included: ?bool, condition: ?string, sold_out: bool, name: ?string}|null
     */
    public static function fromHtml(string $html, string $url): ?array
    {
        $xpath = ProductSourcePageMetadata::document($html);
        if ($xpath === null) {
            return null;
        }
        $product = ProductSourcePageMetadata::ownProduct($xpath, $url);
        $offers = self::offers($product['offers'] ?? null) ?: self::openGraph($xpath);
        $currency = array_values(array_filter(array_column($offers, 'currency')))[0] ?? null;
        $offers = array_values(array_filter($offers, fn (array $offer): bool => ($offer['currency'] ?? $currency) === $currency));
        if ($currency === null || $offers === []) {
            return null;
        }
        $said = fn (string $field): array => array_values(array_unique(array_filter(array_column($offers, $field), fn (mixed $value): bool => $value !== null), SORT_REGULAR));

        return [
            'low' => min(array_column($offers, 'low')),
            'high' => max(array_column($offers, 'high')),
            'offers' => array_sum(array_column($offers, 'offers')),
            'currency' => $currency,
            'vat_included' => count($said('vat_included')) === 1 ? $said('vat_included')[0] : null,
            'condition' => count($said('condition')) === 1 ? $said('condition')[0] : null,
            'sold_out' => ! in_array(false, array_column($offers, 'sold_out'), true),
            'name' => is_scalar($product['name'] ?? null) && trim((string) $product['name']) !== '' ? trim((string) $product['name']) : null,
        ];
    }

    /** @return list<array{low: float, high: float, offers: int, currency: ?string, vat_included: ?bool, condition: ?string, sold_out: bool}> */
    private static function offers(mixed $node, int $depth = 0): array
    {
        if (! is_array($node) || $node === [] || $depth > 3) {
            return [];
        }
        if (array_is_list($node)) {
            return array_merge(...array_map(fn (mixed $offer): array => self::offers($offer, $depth + 1), $node));
        }
        $low = self::amount($node['lowPrice'] ?? null);
        if ($low === null && isset($node['offers'])) {
            return self::offers($node['offers'], $depth + 1);
        }
        $paid = self::paid($node['priceSpecification'] ?? null);
        $low ??= self::amount($node['price'] ?? null) ?? self::amount($paid['price'] ?? null);
        if ($low === null) {
            return [];
        }
        $currency = self::text($node['priceCurrency'] ?? null) ?? self::text($paid['priceCurrency'] ?? null) ?? '';
        $vat = $node['valueAddedTaxIncluded'] ?? $paid['valueAddedTaxIncluded'] ?? null;

        return [[
            'low' => $low,
            'high' => max($low, self::amount($node['highPrice'] ?? null) ?? $low),
            'offers' => max(1, (int) (self::text($node['offerCount'] ?? null) ?? 1)),
            // The standard asks for a code; shops write «Kč» and «€» as well.
            'currency' => $currency === '€' ? 'EUR' : ShopCurrency::read($currency),
            'vat_included' => $vat === null ? null : filter_var($vat, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            'condition' => self::CONDITIONS[self::term($node['itemCondition'] ?? null)] ?? null,
            'sold_out' => in_array(self::term($node['availability'] ?? null), self::SOLD_OUT, true),
        ]];
    }

    /** @return array<string, mixed> of several prices of one offer, the one that is paid */
    private static function paid(mixed $specification): array
    {
        $prices = is_array($specification) ? (array_is_list($specification) ? $specification : [$specification]) : [];

        return array_values(array_filter($prices, fn (mixed $price): bool => is_array($price)
            && ! in_array(self::term($price['priceType'] ?? null), self::NOT_PAID, true)))[0] ?? [];
    }

    /** @return list<array<string, mixed>> */
    private static function openGraph(DOMXPath $xpath): array
    {
        $tag = fn (string $name): ?string => ($node = $xpath->query('//meta[@property="product:'.$name.'" or @property="og:'.$name.'"]/@content')?->item(0)) === null
            ? null : trim((string) $node->nodeValue);

        return self::offers(['price' => $tag('price:amount'), 'priceCurrency' => $tag('price:currency'), 'availability' => $tag('availability')]);
    }

    /** «https://schema.org/InStock», «InStock» and Open Graph's «in stock» are one term. */
    private static function term(mixed $value): string
    {
        return (string) preg_replace('/[^a-z]/', '', strtolower((string) preg_replace('#^.*/#', '', (string) self::text($value))));
    }

    private static function text(mixed $value): ?string
    {
        $value = is_array($value) ? ($value['@id'] ?? $value[0] ?? null) : $value;

        return is_scalar($value) && ! is_bool($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    /** 3505, «3683.00», «3 683,00» and «3 683 Kč» are amounts; zero and words are not. */
    private static function amount(mixed $value): ?float
    {
        $text = (string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', (string) self::text($value));
        if (preg_match('/^\D{0,3}(\d+(?:[.,]\d+)*)\D{0,4}$/u', $text, $found) !== 1) {
            return null;
        }
        // schema.org writes a decimal point; a comma is a decimal one when one or two digits end the number after it.
        $number = preg_match('/^\d+(?:[.]\d{3})*,\d{1,2}$/', $found[1]) === 1 ? strtr($found[1], ['.' => '', ',' => '.']) : str_replace(',', '', $found[1]);

        return is_numeric($number) && (float) $number > 0 ? (float) $number : null;
    }
}
