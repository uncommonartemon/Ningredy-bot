<?php

namespace App\Services\Catalog;

use NumberFormatter;

/**
 * A price as the storefront writes it (resources/js/price.js): whole units, a half as the next one, in the visitor's language.
 * What compares two prices for a buyer compares these: two offers for «1 000 Kč» cost the same, whatever the cards store.
 */
final class ShownPrice
{
    /** The number a buyer reads, and what the link's preview and the structured data state. */
    public static function whole(float $price): int
    {
        return (int) round($price);
    }

    public static function written(float $price, string $currency, string $locale): string
    {
        $whole = self::whole($price);
        $tag = ['cs' => 'cs_CZ', 'uk' => 'uk_UA', 'en' => 'en_US', 'ru' => 'ru_RU'][$locale] ?? 'cs_CZ';
        if (class_exists(NumberFormatter::class)) {
            $format = new NumberFormatter($tag, NumberFormatter::CURRENCY);
            $format->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 0);
            $written = $format->formatCurrency($whole, $currency);
            if ($written !== false) {
                return $written;
            }
        }

        return number_format($whole, 0, ',', ' ').' '.$currency;
    }
}
