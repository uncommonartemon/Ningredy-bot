<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductVariant;

/**
 * A fact is said once on a page of the storefront (decision of 2026-12-18). The shop keeps a product's brand and model
 * and an offer's SKU, part number, GTIN, colour and condition in columns and shows them from there; research writes the
 * same as characteristics, because the pages it reads list them, and a product's page named one code four times. What a
 * page lists - the lines of a card, the specifications, the codes among the product's facts - is decided here, for the
 * offer shown. The characteristics stay where they are: in the admin, in the chat, in the filters.
 */
final class SaidOnce
{
    /** A shorter text is no code of a product, and a bare number is one only as long as the shortest GTIN. */
    private const int CODE = 4;

    private const int NUMBER = 8;

    /**
     * The characteristics a page lists beside the offer: all but those it already says from a column. A value that
     * differs from its column stays: it is a fact, or an error somebody should see.
     *
     * @param  list<array<string, mixed>>  $values  as AttributePresentation::values gives them
     * @return list<array<string, mixed>>
     */
    public static function characteristics(array $values, Product $product, ?ProductVariant $offer): array
    {
        // The model is also said with its maker before it: a processor's «Processor» is its brand and its model.
        $codes = array_values(array_filter(array_map(self::code(...), [$product->model, $product->brand?->name.' '.$product->model,
            $offer?->sku, $offer?->mpn, $offer?->gtin])));

        return array_values(array_filter($values, fn (array $value): bool => ! self::repeats($value['key'], (string) $value['value'], $codes, $product, $offer)));
    }

    /**
     * The keys of the characteristics the page says already while it shows the offer.
     *
     * @param  list<array<string, mixed>>  $values
     * @return list<string>
     */
    public static function said(array $values, Product $product, ?ProductVariant $offer): array
    {
        return array_values(array_unique(array_diff(array_column($values, 'key'),
            array_column(self::characteristics($values, $product, $offer), 'key'))));
    }

    /**
     * The codes a page lists among the product's facts. The SKU stands beside the price; of codes that are one and the
     * same the page keeps the one that says more exactly what it is, a part number before the model.
     *
     * @return array{model: ?string, mpn: ?string, gtin: ?string}
     */
    public static function codes(Product $product, ProductVariant $offer): array
    {
        $said = [self::code($offer->sku)];
        $listed = [];
        foreach (['mpn' => $offer->mpn, 'gtin' => $offer->gtin, 'model' => $product->model] as $name => $value) {
            $code = self::code($value);
            $listed[$name] = blank($value) || ($code !== null && in_array($code, $said, true)) ? null : $value;
            $said[] = $code;
        }

        return ['model' => $listed['model'], 'mpn' => $listed['mpn'], 'gtin' => $listed['gtin']];
    }

    /** @param list<string> $codes what the columns say of the product and the offer, as codes are compared */
    private static function repeats(string $key, string $value, array $codes, Product $product, ?ProductVariant $offer): bool
    {
        $says = fn (?string $column): bool => filled($column) && AttributeValueKeeper::tight($column) === AttributeValueKeeper::tight($value);

        return match ($key) {
            'brand' => (bool) $product->brand?->spells($value),
            'color' => $says($offer?->color),
            // The condition is a column of each offer and never a characteristic (RepeatedColumns).
            RepeatedColumns::CONDITION => $offer !== null,
            // Under its column's own name even a short number is the column's word.
            'sku', 'mpn', 'gtin' => $says($offer?->{$key}) || in_array(self::code($value), $codes, true),
            // A code is the same code whatever the characteristic is called: «Model number», «EAN», «Product code».
            default => in_array(self::code($value), $codes, true),
        };
    }

    /** A code as it is compared: no case, no signs between its parts, a GTIN without its leading zeros. Null when the text is none. */
    private static function code(mixed $value): ?string
    {
        $code = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $value));
        if (ctype_digit($code)) {
            return strlen($code) < self::NUMBER ? null : ltrim($code, '0');
        }

        return mb_strlen($code) < self::CODE ? null : $code;
    }
}
