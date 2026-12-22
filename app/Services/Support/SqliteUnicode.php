<?php

namespace App\Services\Support;

use Collator;
use Illuminate\Database\Connection;
use Normalizer;
use PDO;
use WeakMap;

/**
 * Teaches SQLite to compare text the way a person reads it (decision of 2026-12-02).
 *
 * SQLite's own LIKE, LOWER and UPPER know only the Latin letters A-Z: «процессор» did not find
 * «Процессор», «pamet» did not find «Paměť», and LOWER('Пётр') stayed «Пётр», so a lookup by a
 * lowered name made a second record. The shop is run in Russian and sells in Czech and
 * Ukrainian, so every search in the admin, on the storefront and in the bot's tools was blind to
 * a capital letter. Here the three functions are replaced, once, for every query:
 *
 * - LIKE ignores the case of any letter and the diacritics of Latin letters, and takes «ё» for
 *   «е»; «й» and «ї» stay letters of their own. Wildcards and ESCAPE mean what they mean in SQLite.
 * - LOWER and UPPER change the case of any letter and nothing else.
 * - REGEXP, which SQLite names and leaves out, reads an expression as MySQL does: what is said about letters and case is
 *   said in the expression itself (`SearchWord`, decision of 2026-12-22).
 *
 * MySQL's usual collations already compare this way, so the same query finds the same rows on
 * either database.
 *
 * A pattern is cut at its «%» signs into pieces, and the pieces are looked for one after another,
 * each as far left as it goes - the way SQLite itself reads a pattern. One regular expression for
 * the whole pattern would try the same places again and again, and on a long text it gives up
 * half way and quietly answers «no».
 */
final class SqliteUnicode
{
    /** The languages names can be ordered in: those the catalog is read or translated in. */
    private const array COLLATED = ['cs', 'uk', 'ru', 'en'];

    /** @var array<string, array{bool, bool, list<string>, list<string>}> patterns already read => how to look for them */
    private static array $compiled = [];

    /** @var array<string, string>|null a Latin letter with its diacritic => the bare letter */
    private static ?array $accents = null;

    /** @var array<string, string>|null a bare Latin letter => the same letter with each of its diacritics */
    private static ?array $writings = null;

    /** @var WeakMap<PDO, true>|null the connections that already carry the functions */
    private static ?WeakMap $taught = null;

    /** Every query of an SQLite connection runs on a database that knows the functions, also after a reconnect. */
    public static function attach(Connection $connection): void
    {
        if ($connection->getDriverName() !== 'sqlite') {
            return;
        }
        $connection->beforeExecuting(function (string $query, array $bindings, Connection $connection): void {
            // Right after a disconnect there is no PDO yet: Laravel opens it after this call, and the next query teaches it.
            $pdo = $connection->getPdo();
            if ($pdo instanceof PDO) {
                self::teach($pdo);
            }
        });
    }

    public static function teach(PDO $pdo): void
    {
        self::$taught ??= new WeakMap;
        if (isset(self::$taught[$pdo])) {
            return;
        }
        self::$taught[$pdo] = true;
        // PHP 8.4 gave SQLite its own class; before it the method lived on PDO itself.
        $create = method_exists($pdo, 'createFunction') ? $pdo->createFunction(...) : $pdo->sqliteCreateFunction(...);
        $deterministic = defined('Pdo\Sqlite::DETERMINISTIC') ? constant('Pdo\Sqlite::DETERMINISTIC') : 2048;
        $create('like', self::like(...), -1, $deterministic);
        $create('regexp', self::regexp(...), 2, $deterministic);
        $create('lower', fn (mixed $value): mixed => is_string($value) ? mb_strtolower($value, 'UTF-8') : $value, 1, $deterministic);
        $create('upper', fn (mixed $value): mixed => is_string($value) ? mb_strtoupper($value, 'UTF-8') : $value, 1, $deterministic);
        // Names are ordered by the rules of the language they are read in (decision of 2026-12-05):
        // in Czech «Ch» follows «H» and «Č» follows «C», in Ukrainian «І» stands after «И», and a
        // number inside a name is read as a number. By the codes of the letters «Ігровий» came
        // after «Ноутбук» and «Čaj» after «Zelí».
        if (class_exists(Collator::class)) {
            $collate = method_exists($pdo, 'createCollation') ? $pdo->createCollation(...) : $pdo->sqliteCreateCollation(...);
            foreach (self::COLLATED as $locale) {
                $collator = new Collator($locale);
                $collator->setAttribute(Collator::NUMERIC_COLLATION, Collator::ON);
                $collate(self::collationName($locale), fn (string $left, string $right): int => (int) $collator->compare($left, $right));
            }
        }
    }

    /**
     * `COLLATE …` that orders text by the rules of the language on this connection, or null where
     * there is none (another database orders by its own collation, PHP without intl).
     */
    public static function collation(Connection $connection, string $locale): ?string
    {
        return $connection->getDriverName() === 'sqlite' && class_exists(Collator::class) && in_array($locale, self::COLLATED, true)
            ? 'COLLATE '.self::collationName($locale) : null;
    }

    private static function collationName(string $locale): string
    {
        return 'names_'.$locale;
    }

    /** `value LIKE pattern [ESCAPE escape]`, as SQLite calls it: the pattern comes first. */
    public static function like(mixed $pattern, mixed $value, mixed $escape = null): ?int
    {
        if ($pattern === null || $value === null) {
            return null;
        }
        $pattern = (string) $pattern;
        $escape = $escape === null ? null : (string) $escape;
        $key = strlen($pattern).':'.$pattern.($escape === null ? '' : '|'.$escape);
        if (! isset(self::$compiled[$key])) {
            if (count(self::$compiled) >= 256) {
                self::$compiled = [];
            }
            self::$compiled[$key] = self::compile($pattern, $escape);
        }
        [$open, $loose, $letters, $bytes] = self::$compiled[$key];
        $text = (string) $value;
        // Text that is not UTF-8 cannot be read as letters: it is compared sign by sign, as bytes.
        $unicode = mb_check_encoding($text, 'UTF-8');

        return (int) self::matches($text, $unicode ? $letters : $bytes, $open, $loose, $unicode);
    }

    /** `value REGEXP expression`, as SQLite calls it: the expression comes first. One that cannot be read finds nothing. */
    public static function regexp(mixed $expression, mixed $value): ?int
    {
        return $expression === null || $value === null ? null : (int) (@preg_match("\x01".$expression."\x01u", (string) $value) === 1);
    }

    /**
     * Text as it is compared: lower case, Latin letters without their diacritics, «ё» as «е».
     * Plain Latin text - codes, most product names - takes the short way.
     */
    public static function fold(string $text): string
    {
        if (preg_match('/[\x80-\xff]/', $text) !== 1 || ! mb_check_encoding($text, 'UTF-8')) {
            return strtolower($text);
        }
        $text = mb_strtolower($text, 'UTF-8');
        if (preg_match('/\p{Mn}/u', $text) !== 1) {
            return strtr($text, self::accents());
        }
        // A letter written apart from its mark. The mark is dropped only after a Latin letter or
        // «е»: «й» and «ї» are letters, not «и» and «і» with a mark.
        $apart = Normalizer::normalize($text, Normalizer::FORM_D);
        if (! is_string($apart)) {
            return $text;
        }
        $bare = preg_replace('/(?<=[a-zе])\p{Mn}+/u', '', $apart) ?? $apart;
        $whole = Normalizer::normalize($bare, Normalizer::FORM_C);

        return is_string($whole) ? $whole : $bare;
    }

    /**
     * Whether the pieces stand in the text in their order: the first at the very start unless the
     * pattern opened with «%», the last at the very end unless it closed with one, each as far left
     * as it can be. A piece holds no «%», so looking for it never goes back over the text.
     *
     * @param  list<string>  $pieces  one regular expression each, in order
     */
    private static function matches(string $text, array $pieces, bool $open, bool $loose, bool $unicode): bool
    {
        if ($pieces === []) {
            // Only wildcards, or nothing: «%» takes any text, an empty pattern only an empty one.
            return $open || $loose || $text === '';
        }
        $at = 0;
        $last = count($pieces) - 1;
        foreach ($pieces as $index => $piece) {
            $expression = '/'.($index === 0 && ! $open ? '\G' : '').'(?:'.$piece.')'.($index === $last && ! $loose ? '$' : '')
                .($unicode ? '/isuD' : '/isD');
            if (preg_match($expression, $text, $match, PREG_OFFSET_CAPTURE, $at) !== 1) {
                return false;
            }
            $at = $match[0][1] + strlen($match[0][0]);
        }

        return true;
    }

    /**
     * Every Latin letter Unicode writes with a diacritic, and what is left of it without one. The
     * table is made from Unicode's own decomposition, not written by hand.
     *
     * @return array<string, string>
     */
    private static function accents(): array
    {
        if (self::$accents !== null) {
            return self::$accents;
        }
        $accents = ['ё' => 'е'];
        foreach ([[0x00C0, 0x024F], [0x1E00, 0x1EFF]] as [$from, $to]) {
            for ($code = $from; $code <= $to; $code++) {
                $letter = mb_chr($code, 'UTF-8');
                $apart = Normalizer::normalize($letter, Normalizer::FORM_D);
                $bare = is_string($apart) ? (string) preg_replace('/\p{Mn}+/u', '', $apart) : '';
                if ($bare !== $letter && preg_match('/^[a-z]+$/', $bare) === 1) {
                    $accents[$letter] = $bare;
                }
            }
        }

        return self::$accents = $accents;
    }

    /**
     * A LIKE pattern read once: whether it opens and closes with «%», and the pieces between its «%»
     * signs, each a regular expression in which «_» is one sign and every other sign is itself.
     * After ESCAPE the next sign is taken as written; an ESCAPE sign that ends the pattern makes it
     * match nothing, as in SQLite.
     *
     * @return array{bool, bool, list<string>, list<string>} opens, closes, the pieces for text, the pieces for bytes
     */
    private static function compile(string $pattern, ?string $escape): array
    {
        $isText = mb_check_encoding($pattern, 'UTF-8');
        $signs = $isText ? mb_str_split($pattern) : str_split($pattern);
        if ($escape !== null && $escape !== '') {
            $escape = $isText && mb_check_encoding($escape, 'UTF-8') ? mb_substr($escape, 0, 1) : $escape[0];
        } else {
            $escape = null;
        }

        // The pattern as runs: literal text, «_» or «%».
        $runs = [];
        $literal = '';
        for ($at = 0, $count = count($signs); $at < $count; $at++) {
            $sign = $signs[$at];
            if ($escape !== null && $sign === $escape) {
                if ($at + 1 >= $count) {
                    return [false, false, ['(?!)'], ['(?!)']];
                }
                $literal .= $signs[++$at];
            } elseif ($sign === '%' || $sign === '_') {
                if ($literal !== '') {
                    $runs[] = ['text', $literal];
                    $literal = '';
                }
                $runs[] = [$sign, ''];
            } else {
                $literal .= $sign;
            }
        }
        if ($literal !== '') {
            $runs[] = ['text', $literal];
        }

        $open = ($runs[0][0] ?? null) === '%';
        $loose = $runs !== [] && $runs[array_key_last($runs)][0] === '%';
        $letters = $bytes = [];
        $pieceLetters = $pieceBytes = '';
        foreach ([...$runs, ['%', '']] as [$kind, $run]) {
            if ($kind === '%') {
                if ($pieceLetters !== '') {
                    $letters[] = $pieceLetters;
                    $bytes[] = $pieceBytes;
                }
                $pieceLetters = $pieceBytes = '';
            } elseif ($kind === '_') {
                $pieceLetters .= '.';
                $pieceBytes .= '.';
            } else {
                $pieceLetters .= $isText ? self::anyWriting(self::fold($run)) : preg_quote(strtolower($run), '/');
                $pieceBytes .= preg_quote(strtolower($run), '/');
            }
        }

        return [$open, $loose, $letters, $bytes];
    }

    /**
     * A folded word as an expression that finds it however it is written in the text: a Latin
     * letter with any of its diacritics, in one sign or with the mark apart, and «е» also as «ё».
     */
    public static function anyWriting(string $word): string
    {
        if (self::$writings === null) {
            $writings = [];
            foreach (self::accents() as $letter => $bare) {
                if (strlen($bare) === 1) {
                    $writings[$bare] = ($writings[$bare] ?? '').$letter;
                }
            }
            self::$writings = $writings;
        }

        return implode('', array_map(fn (string $sign): string => match (true) {
            isset(self::$writings[$sign]) => '['.$sign.self::$writings[$sign].']\p{Mn}*',
            strlen($sign) === 1 && $sign >= 'a' && $sign <= 'z' => $sign.'\p{Mn}*',
            $sign === 'е' => '[её]\p{Mn}*',
            default => preg_quote($sign, '/'),
        }, mb_str_split($word)));
    }
}
