<?php

namespace App\Services\Catalog;

use Illuminate\Support\Str;

/**
 * One fact is one filter row (decision of 2026-12-27). A value that is text was a cell of the filter with every word it
 * was written with, so «RDIMM» and «RDIMM (registered DIMM)» were two rows. A note in round brackets at the end explains
 * the value and is not a part of it: the cell is the value without the note, the card and the admin show the value as it
 * was written. The commas between the thousands of a number say nothing either: «5,000 mAh» and «5000 mAh» are one cell.
 * Answers and numbers have the same rule in `YesNo` and `Measure`; this is the one of every other text of a text
 * characteristic. `FilterCell` chooses between the three.
 *
 * The way of a keyword normalizer of a search engine: the text is normalized once, where it is saved, the same rule reads
 * what a filter was ticked with, and the words as written are kept beside it.
 *
 * The only place that knows what a note of a text is and how its cell is written. The migration of 2026-12-27 keeps a frozen copy.
 */
final class TextValue
{
    /** As long as the column of the cell. */
    private const int LONGEST = 255;

    /**
     * What stands before the note, and the note: one bracket or several in a row, brackets inside them closed. A space
     * parts the note from the value: «30 dB(A)» and «Core(TM)» are written with their brackets.
     */
    private const string NOTED = '/^(?<value>.*?[\p{L}\p{N}].*?)\s+(?<note>(?<group>\((?:[^()]++|(?&group))*+\))(?:\s*(?&group))*+)\s*$/usD';

    /** A number with commas between its thousands, as `Measure` reads one: «5,000», «1,550,000»; «0,125» and «1,5» have none. */
    private const string THOUSANDS = '/(?<![\p{L}\p{N}_.,])[1-9][0-9]{0,2}(?:,[0-9]{3})+(?![0-9]|,[0-9]|\.[0-9]{3})/u';

    /** The value without its final note: «FCLGA1700 (LGA 1700)» is «FCLGA1700». */
    public static function bare(string $value): string
    {
        return self::parts($value)[0];
    }

    /** The final note with its brackets, «(LGA 1700)»; null for a value without one. */
    public static function note(string $value): ?string
    {
        return self::parts($value)[1];
    }

    /** A value with a note after it; the value alone without one. */
    public static function noted(string $value, ?string $note): string
    {
        return $note === null ? $value : $value.' '.$note;
    }

    /** The text whole, note and thousands included, as a cell: small letters, as long as the column. */
    public static function whole(string $value): string
    {
        return self::trimmed(mb_substr(Str::lower(self::trimmed($value)), 0, self::LONGEST));
    }

    /** Spaces of any kind and characters nobody sees (U+200B, U+FEFF) off both ends: what a web request loses there too, so the cell a page names is the cell it asks for. */
    public static function trimmed(string $value): string
    {
        return Str::trim($value);
    }

    /** The cell of a text of a text characteristic (`FilterCell` is the one of any value). The cell of a cell is the cell itself, so an address that names one keeps ticking it. */
    public static function cell(string $value): string
    {
        // Once more after the cut: a long text may end in a bracket only where the column does.
        return self::plain(mb_substr(Str::lower(self::plain($value)), 0, self::LONGEST));
    }

    /** Without the note and without the commas of the thousands. */
    private static function plain(string $value): string
    {
        $bare = self::bare($value);

        return preg_replace_callback(self::THOUSANDS, fn (array $number): string => str_replace(',', '', $number[0]), $bare) ?? $bare;
    }

    /** @return array{0: string, 1: ?string} */
    private static function parts(string $value): array
    {
        $value = self::trimmed($value);
        // The last bracket of a list is the note of its last part, not of the whole: «2 × USB-A; 2 × USB-C (10 Gbps)». A list has
        // a semicolon between its parts, or a bracket after an earlier one, «HDMI (x1), DP (x2)». A bracket nobody closed cuts nothing.
        if (preg_match(self::NOTED, $value, $match) !== 1 || strpbrk($match['value'], '();') !== false) {
            return [$value, null];
        }

        return [self::trimmed($match['value']), $match['note']];
    }
}
