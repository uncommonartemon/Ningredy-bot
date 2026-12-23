<?php

namespace App\Services\Catalog;

/**
 * Which codes stand whole in a text somebody typed or read off a sticker (decision of 2026-12-22). The text was cut into
 * words and each word compared with a code, and a code is not always one word: a maker prints «HMCG78AGBSA095N BA», a
 * reader puts «PN:» before it or leaves the hyphen out, a barcode is typed «4 711378 429640» or with the zero its short
 * form lost. The item was in the catalog, the assistant did not see it and went to pay for a search.
 *
 * So the other way round: every code of the catalog is looked for in the text, by its letters and digits, whatever signs
 * part them. It begins and ends where a run of them does: a family code that a longer one begins with is not in it.
 *
 * A small print is misread as well, by the eye and by a model that reads a photo: «…-CRCQ0» for «…-CRC0Q», «MTAB…» for
 * «MTA8…». A code that is another only by signs that look alike is that code.
 */
final readonly class TypedCodes
{
    /** A code of fewer signs, or without a digit, is a word anybody types. */
    private const int LEAST = 5;

    /** Signs read for one another. */
    private const array ALIKE = ['o' => '0', 'q' => '0', 'd' => '0', 'i' => '1', 'l' => '1', 'z' => '2', 's' => '5', 'g' => '6', 'b' => '8'];

    /** A code this long is known though a sign of it is misread; a shorter one is another by any sign. */
    private const int LONG = 9;

    /** As long as codes get, the joined lines of a sticker included. */
    private const int MOST = 60;

    private string $text;

    /** @var list<array{0: int, 1: int}> where every run of letters or digits begins and ends in the text */
    private array $runs;

    /** @var array<string, list<array{0: int, 1: int}>> what runs that follow each other make => the first and the last of them */
    private array $made;

    /** @var array<string, array{0: int, 1: int}> the same, by signs that look alike */
    private array $alike;

    public function __construct(string $text)
    {
        $this->text = mb_strtolower(mb_scrub($text));
        preg_match_all('/[\p{L}\p{N}]+/u', $this->text, $found, PREG_OFFSET_CAPTURE);
        $runs = [];
        $made = [];
        foreach ($found[0] as [$run, $at]) {
            $runs[] = [$at, $at + strlen($run)];
        }
        foreach (array_keys($runs) as $first) {
            $code = '';
            for ($last = $first; $last < count($runs) && strlen($code .= $found[0][$last][0]) <= self::MOST; $last++) {
                $made[self::plain($code)][] = [$first, $last];
            }
        }
        $this->runs = $runs;
        $this->made = $made;
        $alike = [];
        foreach ($made as $code => $places) {
            $alike[self::alike((string) $code)] ??= $places[0];
        }
        $this->alike = $alike;
    }

    /**
     * The code as the text has it: null when it is not there. `line` is the longer code it is a part of - a sticker joins a
     * lot, a date or a serial to a part number («9DE00441-VEUR548G6028K») - with what is left of that line without the
     * code; both are null when the code stands by itself. `misread` is how the text has it when a sign or two are others
     * that look the same.
     *
     * @return array{line: ?string, rest: ?string, misread?: string}|null
     */
    public function standing(?string $code): ?array
    {
        $plain = self::plain((string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $code)));
        $part = null;
        foreach (strlen($plain) < self::LEAST || preg_match('/\d/', $plain) !== 1 ? [] : $this->made[$plain] ?? [] as [$first, $last]) {
            [$from, $to] = [$first, $last];
            while ($from > 0 && $this->joined($from - 1)) {
                $from--;
            }
            while ($to < count($this->runs) - 1 && $this->joined($to)) {
                $to++;
            }
            if ([$from, $to] === [$first, $last]) {
                return ['line' => null, 'rest' => null];
            }
            $part ??= ['line' => $this->cut($from, $to), 'rest' => trim(($from < $first ? $this->cut($from, $first - 1) : '')
                .' '.($last < $to ? $this->cut($last + 1, $to) : ''))];
        }
        $read = $part === null && self::isLong($plain) ? $this->alike[self::alike($plain)] ?? null : null;

        return $read === null ? $part : ['line' => null, 'rest' => null, 'misread' => $this->cut(...$read)];
    }

    /**
     * By how many signs a code of the text differs from this one, when it is one or two: a slip of the hand, or the next
     * size of the same line («…-32» and «…-64»), so it only says where to look.
     */
    public function away(?string $code): ?int
    {
        $plain = self::plain((string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $code)));
        if (! self::isLong($plain)) {
            return null;
        }
        $away = 3;
        foreach (array_keys($this->made) as $typed) {
            if (self::isLong((string) $typed) && abs(strlen((string) $typed) - strlen($plain)) < $away) {
                $away = min($away, levenshtein((string) $typed, $plain));
            }
        }

        return $away < 3 ? $away : null;
    }

    /** Long enough to be another code by more than a slip, and of letters and digits both: a number alone is another one by any sign. */
    private static function isLong(string $plain): bool
    {
        return strlen($plain) >= self::LONG && preg_match('/\d/', $plain) === 1 && ! ctype_digit($plain);
    }

    /** Whether a run and the one after it are joined into one code, by a hyphen, a dot or a slash. */
    private function joined(int $run): bool
    {
        return preg_match('~^[-./]+$~', substr($this->text, $this->runs[$run][1], $this->runs[$run + 1][0] - $this->runs[$run][1])) === 1;
    }

    private function cut(int $first, int $last): string
    {
        return substr($this->text, $this->runs[$first][0], $this->runs[$last][1] - $this->runs[$first][0]);
    }

    private static function alike(string $plain): string
    {
        return strtr($plain, self::ALIKE);
    }

    /** A barcode is the same number with the zeros its longer form begins with and without them (GS1). */
    private static function plain(string $code): string
    {
        return ctype_digit($code) ? ltrim($code, '0') : $code;
    }
}
