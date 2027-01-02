<?php

namespace App\Services\Catalog;

/**
 * How many pieces are sold as one offer (decision of 2026-12-28): the only place that reads it, however the card writes it -
 * its count of modules («2», «Kit of 2», «dva»), its layout or capacity («2 × 16 GB», «32 GB (2 modules)») or its name alone.
 * A filter has one row for 32 GB; a buyer of one module and a buyer of two buy different things.
 */
final class PieceCount
{
    private const string SIZE = '(?:gb|tb|гб|тб)(?![\p{L}\d])';

    private const string PIECE = '(?:modul|pieces?\b|pcs\b|packs?\b|sticks?\b|dimms?\b|ks\b|kus|модул|шт)';

    private const string KIT = '(?<![\p{L}\d])(?:kit|set|sad[ay]|набор|набір|комплект)(?![\p{L}\d])';

    /** A small number said in a word, in the languages cards come in. */
    private const array WORDS = [
        1 => 'one|jeden|jedna|jedno|один|одна|одно', 2 => 'two|dva|dvě|два|две|дві', 3 => 'three|tři|три', 4 => 'four|čtyři|четыре|чотири',
        6 => 'six|šest|шесть|шість', 8 => 'eight|osm|восемь|вісім',
    ];

    /**
     * @param  string|null  $count  the characteristic that counts the modules
     * @param  list<string>  $sizes  the characteristics that write a size: the capacity, the layout
     * @return int one where nothing says more; nought for a kit whose count nobody wrote, which is alike to no counted offer
     */
    public static function of(string $title, ?string $count = null, array $sizes = []): int
    {
        $count = self::inDigits((string) $count);
        $named = array_filter([...array_map(self::written(...), [$title, $count, ...$sizes]), self::counted($count)]);
        if ($named !== []) {
            return max($named);
        }

        return preg_match('/'.self::KIT.'/iu', $title.' '.$count) === 1 ? 0 : 1;
    }

    /** What a text says itself: «2 × 16 GB», «16 GB × 2», «2 modules», «kit of 2». */
    private static function written(string $text): ?int
    {
        $text = self::inDigits($text);
        foreach (['(?<![\p{L}\d.,])(\d{1,2})\s*[×xх]\s*\d+(?:[.,]\d+)?\s*'.self::SIZE, self::SIZE.'\s*[×xх]\s*(\d{1,2})(?![\p{L}\d.,]|\s*'.self::SIZE.')',
            '(?<![\p{L}\d.,])(\d{1,2})[\s-]*'.self::PIECE, self::KIT.'\s*(?:of|z|ze|из|із|з)?\s*(\d{1,2})(?![\p{L}\d.,]|\s*(?:[×xх]\s*\d|'.self::SIZE.'))'] as $way) {
            if (preg_match('/'.$way.'/iu', $text, $said) === 1) {
                return (int) $said[1];
            }
        }

        return null;
    }

    /** A characteristic that only counts begins with its number; «1 kit» counts kits. */
    private static function counted(string $count): ?int
    {
        return preg_match('/^\s*(\d{1,2})(?![\p{L}\d.,])(?!\s*'.self::KIT.')/iu', $count, $said) === 1 ? (int) $said[1] : null;
    }

    private static function inDigits(string $text): string
    {
        foreach (self::WORDS as $number => $words) {
            $text = (string) preg_replace('/(?<![\p{L}\d])(?:'.$words.')(?![\p{L}\d])/iu', (string) $number, $text);
        }

        return $text;
    }
}
