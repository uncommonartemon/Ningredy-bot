<?php

namespace App\Services\Catalog;

use App\Services\Products\CatalogLocales;

/**
 * Numbers inside a text are shown the way its reader writes them (decision of 2026-12-17). The cards' texts
 * are translated with the English signs kept, so a Czech read «Až 14,700 MB/s» as fourteen point seven and
 * «3.4 GHz» in a notation nobody there uses. In Czech, Ukrainian and Russian a decimal is written with a comma
 * and thousands are grouped with a space. Four digits stand together in every language, English among them: «7200 rpm»
 * (decision of 2026-12-27).
 *
 * The English source decides. A number written there with thousands commas gets spaces that do not break
 * wherever it stands as written, and a number it writes with four digits stands together however the translation parts
 * them, «5,100» or «5 100». A real decimal comma is never touched, «1187 g (1,187 kg)» of the source's «1.187 kg», nor are two
 * numbers that stand side by side: where the source leaves it open which it is, the text stays as written. A decimal point becomes a comma where
 * the number is a quantity: a unit follows it, or follows the chain it stands in («613.7 × 214.0 × 529.2 mm»,
 * «16.9–17.9 mm», «2.4/5/6 GHz»), or the same number is a quantity in the English source and nowhere there a
 * name («6.3palcový», «15.6 дюймів»: the words of a language need no list of their own). Names and versions
 * keep their point: «PCIe 4.0 x4», «USB 3.2 Gen 2», «802.11ax», «HDMI 2.1». One to three digits, a point and
 * exactly three digits («14.700») change only when the source has that very number as a quantity: it could be
 * thousands written with a point. The units come from `Measure`.
 *
 * Done once, on the server, where a page's payload is made: the page reads ready `translations` and holds no
 * copy of the rule. Stored texts stay as they are; in English only the comma of a four-digit number goes.
 */
final class LocalNumbers
{
    private const string NBSP = "\u{00A0}";

    /** @var array{any: string, at: string, thousands: string, four: string}|null */
    private static ?array $patterns = null;

    /** A text as a reader of the language writes its numbers; one the shop does not translate into reads the English. */
    public static function in(string $text, ?string $english, string $locale): string
    {
        if (preg_match('/\d/', $text) !== 1) {
            return $text;
        }
        $source = (string) $english;
        $patterns = self::patterns();
        $text = self::together($text, $source, $patterns['four']);
        if (! array_key_exists($locale, CatalogLocales::TRANSLATION_OPTIONS)) {
            return $text;
        }
        if (preg_match_all($patterns['thousands'], $source, $found) > 0) {
            // Four digits are `together()`'s; a comma the translation writes for the source's decimal point is left alone.
            $tokens = array_values(array_filter(array_unique($found[1]), fn (string $token): bool => strlen($token) > 5
                && ! self::decimal($text, $source, ...explode(',', $token, 2))));
            usort($tokens, fn (string $left, string $right): int => strlen($right) <=> strlen($left));
            foreach ($tokens as $token) {
                // A comma right after the number ends a clause, «1,000, not 2,000»; a comma and a digit continue it.
                $text = (string) preg_replace('/(?<![\w.,])'.preg_quote($token, '/').'(?![0-9]|,[0-9])/u', str_replace(',', self::NBSP, $token), $text);
            }
        }
        $quantities = [];
        $names = [];
        if (preg_match_all($patterns['any'], $source, $all, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($all[0] as [$token, $at]) {
                if (preg_match($patterns['at'], $source, $unused, 0, $at) === 1) {
                    $quantities[$token] = true;
                } else {
                    $names[$token] = true;
                }
            }
        }

        return (string) preg_replace_callback($patterns['any'], function (array $match) use ($text, $patterns, $quantities, $names): string {
            [$token, $at] = $match[0];
            $quantity = isset($quantities[$token]);
            if (strlen($match[2][0]) === 3 && strlen($match[1][0]) <= 3 && ! $quantity) {
                return $token;
            }

            return preg_match($patterns['at'], $text, $unused, 0, $at) === 1 || ($quantity && ! isset($names[$token]))
                ? str_replace('.', ',', $token) : $token;
        }, $text, -1, $count, PREG_OFFSET_CAPTURE);
    }

    /** The four-digit numbers of the source written together in a text that parts them with a comma or a space. */
    private static function together(string $text, string $source, string $four): string
    {
        preg_match_all($four, $source, $found, PREG_SET_ORDER);
        foreach (array_count_values(array_map(fn (array $number): string => $number[1].$number[2], $found)) as $number => $times) {
            [$thousand, $rest] = [substr((string) $number, 0, 1), substr((string) $number, 1)];
            // The translation has the number as often as the source: what else looks like it is something else.
            if (preg_match_all("/(?<![\\w.,]){$number}(?![0-9]|,[0-9]|\\.[0-9]{3})/u", $text) >= $times) {
                continue;
            }
            $signs = (self::decimal($text, $source, $thousand, $rest) ? '' : ',')
                // Two numbers side by side in the source, «Gen 3 200 W» or «Wi-Fi 7, 250 W», are two in the translation.
                .(preg_match("/(?<![\\w.,]){$thousand}(?![,.][0-9])[^\\p{L}\\p{N}]+{$rest}(?![0-9])/u", $source) === 1 ? '' : '\s\x{00A0}\x{202F}');
            if ($signs !== '') {
                $text = (string) preg_replace("/(?<![\\w.,])(?<![0-9][\\s\\x{00A0}\\x{202F}]){$thousand}[{$signs}]{$rest}(?![0-9]|[,\\s\\x{00A0}\\x{202F}][0-9]{3}(?![0-9])|,[0-9])/u", $number, $text);
            }
        }

        return $text;
    }

    /**
     * Whether the source has a decimal of these digits, «1.187» or «1.25» of «1,250», that the text does not have as one: a comma
     * between them may be its decimal comma.
     */
    private static function decimal(string $text, string $source, string $whole, string $rest): bool
    {
        if (strlen($rest) !== 3) {
            return false;
        }
        $fraction = rtrim($rest, '0');
        $written = fn (string $sign): string => "/(?<![\\w.,]){$whole}{$sign}".($fraction === '' ? '0+' : $fraction.'0*').'(?![0-9])/u';

        return preg_match_all($written('\.'), $source) > preg_match_all($written("(?!,{$rest}(?![0-9]))[.,]"), $text);
    }

    /**
     * A card's field in a language as its reader sees it: the translation when there is one, else the English source,
     * with the reader's numbers (`CatalogLocales::cardText()`, for a card shown in one language, as in Telegram).
     *
     * @param  array<string, mixed>|null  $translations
     */
    public static function cardText(?array $translations, string $field, ?string $source, string $locale): string
    {
        return self::in(CatalogLocales::cardText($translations, $field, $source, $locale), $source, $locale);
    }

    /**
     * A value's translations as its readers see them (locale => text). A stored one is shown with the reader's
     * numbers; a language without one gets the English text with its numbers when no language has a translation
     * and that differs from the English, so the page that falls back to the English source shows it right. Where
     * some language has a translation, a reader without one falls back to that language, as the page does. So does an
     * English visitor, to the shop's main language: where the text set for a reader is the English one, untranslated
     * or the same word for word («1.59 kg»), the English stands beside it.
     *
     * @param  array<string, mixed>|null  $translations
     * @param  string  $english  the text the page shows without a translation: the value, with its unit when it is a bare number
     * @return array<string, mixed>
     */
    public static function flat(?array $translations, string $english): array
    {
        $shown = (array) $translations;
        $own = self::in($english, $english, CatalogLocales::CONTENT_SOURCE);
        $stored = array_filter(array_intersect_key($shown, CatalogLocales::TRANSLATION_OPTIONS), fn (mixed $text): bool => is_string($text) && trim($text) !== '');
        foreach (array_keys(CatalogLocales::TRANSLATION_OPTIONS) as $locale) {
            $text = isset($stored[$locale]) ? self::in($stored[$locale], $english, $locale)
                : ($stored === [] && trim($english) !== '' ? self::in($english, $english, $locale) : null);
            if ($text !== null && $text !== ($stored[$locale] ?? $english)) {
                $shown[$locale] = $text;
                if (($stored[$locale] ?? $english) === $english) {
                    $shown[CatalogLocales::CONTENT_SOURCE] = $own;
                }
            }
        }

        return $shown;
    }

    /**
     * A card's translations as its readers see them (locale => field => text), for the fields given with their
     * English source: a title, a description, a configuration's name. As `flat()`, field by field.
     *
     * @param  array<string, mixed>|null  $translations
     * @param  array<string, ?string>  $english  field => the stored English text
     * @param  array<string, ?string>  $before  the same for texts the page reads before another's - a configuration's title
     *                                          before its product's: a stored one is shown, and none is added
     * @return array<string, mixed>
     */
    public static function fields(?array $translations, array $english, array $before = []): array
    {
        $shown = (array) $translations;
        foreach ([...$english, ...$before] as $field => $source) {
            $source = (string) $source;
            $own = self::in($source, $source, CatalogLocales::CONTENT_SOURCE);
            $stored = [];
            foreach (array_keys(CatalogLocales::TRANSLATION_OPTIONS) as $locale) {
                $text = is_array($shown[$locale] ?? null) ? ($shown[$locale][$field] ?? null) : null;
                if (is_string($text) && trim($text) !== '') {
                    $stored[$locale] = $text;
                }
            }
            foreach (array_keys(CatalogLocales::TRANSLATION_OPTIONS) as $locale) {
                if (isset($shown[$locale]) && ! is_array($shown[$locale])) {
                    continue;
                }
                $text = isset($stored[$locale]) ? self::in($stored[$locale], $source, $locale)
                    : ($stored === [] && ! array_key_exists($field, $before) && trim($source) !== '' ? self::in($source, $source, $locale) : null);
                if ($text !== null && $text !== ($stored[$locale] ?? $source)) {
                    $shown[$locale] = [...($shown[$locale] ?? []), $field => $text];
                    if (($stored[$locale] ?? $source) === $source) {
                        $shown[CatalogLocales::CONTENT_SOURCE] = [...(array) ($shown[CatalogLocales::CONTENT_SOURCE] ?? []), $field => $own];
                    }
                }
            }
        }

        return $shown;
    }

    /** @return array{any: string, at: string, thousands: string, four: string} */
    private static function patterns(): array
    {
        if (self::$patterns !== null) {
            return self::$patterns;
        }
        $notations = Measure::textNotations();
        $quoted = fn (array $list): string => implode('|', array_map(fn (string $notation): string => preg_quote($notation, '/'), $list));
        $space = '[\s\x{00A0}\x{202F}]';
        // A unit after the number: a word, with or without a space or a hyphen - but one lower-case letter only after a
        // space («802.11g» is a name, «5 g» a mass) - or a sign.
        $unit = "(?:{$space}?-?(?:(?![a-zµ](?![\\w\\/²]))(?:{$quoted($notations['words'])}))(?![\\w])"
            ."|{$space}(?:{$quoted($notations['words'])})(?![\\w])|{$space}?(?:{$quoted($notations['signs'])}))";
        $number = '\d+(?:[.,]\d+)?';
        // The chain a number stands in before the unit: «× 214.0», «–17.9», «± 0.5», «/5/6», «to 20». A letter x multiplies
        // with spaces on both sides or on neither («0.6 x 13.5», «13.5x4.4»); «4.0 x4» counts the lanes of a PCIe 4.0 link.
        $chain = "(?:(?:{$space}*(?:×|–|-|—|±|\\/){$space}*|{$space}+(?:x|X|to|až|до){$space}+|[xX])(?:±{$space}*)?{$number})*";

        return self::$patterns = [
            'any' => '/(?<![\w.,])(\d+)\.(\d+)(?![\d.])/u',
            'at' => "/\\G(\\d+)\\.(\\d+)(?![\\d.])(?={$chain}{$unit})/u",
            'four' => '/(?<![\w.,])([1-9]),?(\d{3})(?![0-9]|,[0-9]|\.[0-9]{3})/u',
            'thousands' => '/(?<![\w.,])(\d{1,3}(?:,\d{3})+)(?![0-9]|,[0-9]|\.[0-9]{3})/u',
        ];
    }
}
