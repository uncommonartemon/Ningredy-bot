<?php

namespace App\Services\Catalog;

use App\Services\Products\CatalogLocales;

/**
 * «Да» and «Нет» are not text (decision of 2026-12-14). A characteristic that says whether a
 * product has a property - ECC, XMP, lighting, a buffer - is kept as free text, and research wrote
 * the answer with a tail of its own every time: «No», «No (non-ECC)», «No, non-ECC». A filter row is
 * a value's `normalized_value`, so every tail was a row of its own. A value that begins with a
 * yes/no word is that answer with an optional note: a filter has one «Да» and one «Нет», whatever
 * the notes say, and the card shows the value as it was written. No model is asked: this is a rule
 * of reading, the same for every characteristic, category and language.
 *
 * The only place that knows the words. The admin's dictionary has a «Нет» of its own, and there
 * it means «not in stock»: the words of an answer come from this table, never from `__()`.
 */
final class YesNo
{
    /** The filter's cell of an answer: what `normalized_value` holds for it. */
    public const string YES = 'yes';

    public const string NO = 'no';

    /**
     * An answer: the word alone, or the word and then - after spaces, if any - a comma, a
     * semicolon, a colon, an opening bracket, a long dash, a hyphen with a space before it, or a
     * final full stop. «No OS», «No-Frost», «None», «Non-ECC», «Yes/No» and «Нет данных» are not answers.
     */
    private const string ANSWER = '/^\s*(?<word>yes|true|да|так|ano|no|false|нет|ні|ne)\s*(?:$|\.\s*$|(?<separator>[,;:(\[—–]|(?<=\s)-)(?<note>.*)$)/isuD';

    /** The words of the pattern that say yes; the others say no. */
    private const array SAY_YES = ['yes', 'true', 'да', 'так', 'ano'];

    /** How each language writes an answer: yes, no. */
    private const array WORDS = ['en' => ['Yes', 'No'], 'ru' => ['Да', 'Нет'], 'uk' => ['Так', 'Ні'], 'cs' => ['Ano', 'Ne']];

    /** A note in brackets is read without them. */
    private const array BRACKETS = ['(' => ')', '[' => ']'];

    /**
     * The answer a value gives, or null when it is no answer. A «1» or a «0» is one only for a
     * characteristic of the yes/no type ($digits), and only as the whole value: «Number of slots: 1»
     * is a number.
     */
    public static function read(string $value, bool $digits = false): ?bool
    {
        if ($digits && in_array(self::trimmed($value), ['1', '0'], true)) {
            return self::trimmed($value) === '1';
        }
        if (preg_match(self::ANSWER, $value, $match) !== 1) {
            return null;
        }

        return in_array(mb_strtolower($match['word']), self::SAY_YES, true);
    }

    /** What a value says after its answer, without the sign between and the brackets around it; null for a bare word. */
    public static function note(string $value): ?string
    {
        if (preg_match(self::ANSWER, $value, $match) !== 1 || ($match['separator'] ?? '') === '') {
            return null;
        }
        // An opening bracket is a separator and the start of the note at once: «(ECC) on servers» keeps it.
        $note = self::trimmed(isset(self::BRACKETS[$match['separator']]) ? $match['separator'].$match['note'] : $match['note']);
        $note = self::unwrapped($note);

        return $note === '' ? null : $note;
    }

    /** Whether a value is an answer with nothing to note: «Yes», «да», «No.». */
    public static function bare(string $value, bool $digits = false): bool
    {
        return self::read($value, $digits) !== null && self::note($value) === null;
    }

    /** An answer in a language; in the catalog's own (English) for a language the table does not have. */
    public static function word(bool $answer, string $locale): string
    {
        return (self::WORDS[$locale] ?? self::WORDS[CatalogLocales::CONTENT_SOURCE])[$answer ? 0 : 1];
    }

    /**
     * An answer in every language a card is translated into: a bare answer never waits for the
     * translator and never shows English on a Czech page.
     *
     * @return array<string, string>
     */
    public static function translations(bool $answer): array
    {
        $translations = [];
        foreach (array_keys(CatalogLocales::TRANSLATION_OPTIONS) as $locale) {
            $translations[$locale] = self::word($answer, $locale);
        }

        return $translations;
    }

    /** An answer with a note, as the keeper of values writes a value it joined to the answer: «Yes (XMP 3.0)». */
    public static function noted(bool $answer, string $note, string $locale = CatalogLocales::CONTENT_SOURCE): string
    {
        $note = self::trimmed($note);

        return self::word($answer, $locale).($note === '' ? '' : ' ('.$note.')');
    }

    /** The filter's cell of an answer. */
    public static function key(bool $answer): string
    {
        return $answer ? self::YES : self::NO;
    }

    /** The answer a filter's cell stands for; null for the cell of any other value. */
    public static function ofKey(mixed $cell): ?bool
    {
        return match ($cell) {
            self::YES => true,
            self::NO => false,
            default => null,
        };
    }

    /** A cell's place in a filter's list: «Да» before «Нет», both before any other value of the characteristic. */
    public static function place(mixed $cell): int
    {
        return match (self::ofKey($cell)) {
            true => 0,
            false => 1,
            null => 2,
        };
    }

    /**
     * The cell a filter's value stands for: an answer's own, any other value itself. A filter kept
     * from before this rule - an address, a saved table - still names «no (unbuffered)».
     */
    public static function cell(string $value): string
    {
        $answer = self::read($value);

        return $answer === null ? $value : self::key($answer);
    }

    /** A note in one pair of brackets loses them: «(registered)», never «(a) and (b)». */
    private static function unwrapped(string $note): string
    {
        $open = mb_substr($note, 0, 1);
        $close = self::BRACKETS[$open] ?? null;
        if ($close === null || mb_substr($note, -1) !== $close) {
            return $note;
        }
        $signs = mb_str_split($note);
        $depth = 0;
        foreach ($signs as $at => $sign) {
            $depth += $sign === $open ? 1 : ($sign === $close ? -1 : 0);
            if ($depth === 0 && $at < count($signs) - 1) {
                return $note;
            }
        }

        return $depth === 0 ? self::trimmed(mb_substr($note, 1, -1)) : $note;
    }

    /** Spaces of any kind off both ends: a value pasted from a page may end in a non-breaking one. */
    private static function trimmed(string $text): string
    {
        return (string) preg_replace('/^\s+|\s+$/uD', '', $text);
    }
}
