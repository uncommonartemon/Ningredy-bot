<?php

namespace App\Services\Catalog;

/**
 * The plain word a part is chosen by, read from what its card says (decision of 2026-12-28): «DDR4 SDRAM» is DDR4,
 * «FCLGA1700» and «LGA 1700» are the socket 1700, «M.2 2230, single-sided» is an M.2 2230. The filter keeps every spelling
 * as a row of its own; a buyer looks for one thing. As `PlainColour` knows the words of colours and `ModuleFormat` those of
 * memory formats, this class alone knows these. Reading only: the card and the filter keep what was written.
 */
final class PlainPart
{
    /** key of the characteristic => [how the word is said, the words that name it: what a buyer looks for is captured] */
    private const array WORDS = [
        'memory_type' => ['%s', '((?:lp)?ddr\d[lux]?)'],
        'socket' => ['%s', '(?|(?:fc)?lga[ -]?(\d{3,4}(?:-v?\d)?)(?!\d|\/\d)|(am\d))'],
        'form_factor' => ['M.2 %s', 'm\.2[ -]?(\d{4,5})(?!\d|\/\d)'],
    ];

    /** Null where no word is known, or where the text names two things: such a value stays as it is written. */
    public static function word(string $key, string $written): ?string
    {
        if (! isset(self::WORDS[$key])) {
            return null;
        }
        [$said, $words] = self::WORDS[$key];
        preg_match_all('/(?<![\p{L}\d])'.$words.'(?![\p{L}\d])/iu', $written, $named);
        $named = array_unique(array_map(strtoupper(...), $named[1]));

        return count($named) === 1 ? sprintf($said, reset($named)) : null;
    }

    /**
     * Whether two cells of one characteristic say the same thing: they are one cell, or one is only another spelling of the
     * other. What a cell says besides the word («DDR4-2666», «single-sided») is a difference.
     */
    public static function same(string $key, string $one, string $other): bool
    {
        $spelled = fn (string $cell): string => match ($key) {
            'memory_type' => (string) preg_replace('/(?<=\d|\d[lux]) sdram$/', '', $cell),
            'socket' => (string) preg_replace('/^(?:fc)?lga[ -]?(?=\d)/', 'lga', $cell),
            default => $cell,
        };

        return $spelled($one) === $spelled($other) || ($key === 'module_type' && ModuleFormat::same($one, $other));
    }
}
