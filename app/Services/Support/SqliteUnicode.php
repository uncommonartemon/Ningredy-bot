<?php

namespace App\Services\Support;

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
 *
 * MySQL's usual collations already compare this way, so the same query finds the same rows on
 * either database.
 */
final class SqliteUnicode
{
    private const string ANY = "\0%";

    private const string ONE = "\0_";

    /** @var array<string, array{string, string}> patterns already read: pattern and escape => the expression for text, the same for bytes */
    private static array $compiled = [];

    /** @var array<string, string>|null a Latin letter with its diacritic => the bare letter */
    private static ?array $accents = null;

    /** @var array<string, string>|null a bare Latin letter => the expression for every way it is written */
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
            self::teach($connection->getPdo());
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
        $create('lower', fn (mixed $value): mixed => is_string($value) ? mb_strtolower($value, 'UTF-8') : $value, 1, $deterministic);
        $create('upper', fn (mixed $value): mixed => is_string($value) ? mb_strtoupper($value, 'UTF-8') : $value, 1, $deterministic);
    }

    /** `value LIKE pattern [ESCAPE escape]`, as SQLite calls it: the pattern comes first. */
    public static function like(mixed $pattern, mixed $value, mixed $escape = null): ?int
    {
        if ($pattern === null || $value === null) {
            return null;
        }
        $key = $pattern."\0".($escape ?? '');
        if (! isset(self::$compiled[$key])) {
            if (count(self::$compiled) >= 256) {
                self::$compiled = [];
            }
            self::$compiled[$key] = self::compile((string) $pattern, $escape === null ? '' : (string) $escape);
        }
        [$letters, $bytes] = self::$compiled[$key];
        $text = (string) $value;
        // The text is read as it is, however long: the expression itself knows that a letter may
        // be capital or carry a diacritic, so nothing is rewritten row by row.
        $found = preg_match($letters, $text);

        // Not text at all (bytes that are not UTF-8): compared byte by byte.
        return (int) (($found === false ? preg_match($bytes, $text) : $found) === 1);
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
     * A LIKE pattern read once, as a regular expression over folded letters: «%» is any run of
     * signs, «_» is one sign, the sign after ESCAPE is taken as written.
     *
     * @return array{string, string} the expression for text, and the same for what is not UTF-8
     */
    private static function compile(string $pattern, string $escape): array
    {
        $text = mb_check_encoding($pattern, 'UTF-8');
        $escape = $escape === '' ? null : ($text ? mb_substr($escape, 0, 1) : $escape[0]);
        $pieces = [];
        $literal = '';
        $signs = $text ? mb_str_split($pattern) : str_split($pattern);
        for ($at = 0, $count = count($signs); $at < $count; $at++) {
            $sign = $signs[$at];
            if ($escape !== null && $sign === $escape && $at + 1 < $count) {
                $literal .= $signs[++$at];
            } elseif ($sign === '%' || $sign === '_') {
                if ($literal !== '') {
                    $pieces[] = self::fold($literal);
                    $literal = '';
                }
                $wildcard = $sign === '%' ? self::ANY : self::ONE;
                if (! ($wildcard === self::ANY && end($pieces) === self::ANY)) {
                    $pieces[] = $wildcard;
                }
            } else {
                $literal .= $sign;
            }
        }
        if ($literal !== '') {
            $pieces[] = self::fold($literal);
        }

        // A pattern that begins or ends with «%» is simply not tied to that end of the text.
        $open = ($pieces[0] ?? null) === self::ANY;
        $loose = count($pieces) > 0 && end($pieces) === self::ANY;
        $inner = array_slice($pieces, $open ? 1 : 0, $loose && count($pieces) > 1 ? -1 : null);
        if ($open && $loose && count($pieces) === 1) {
            $inner = [];
        }
        $build = fn (callable $word): string => '/'.($open ? '' : '^').implode('', array_map(fn (string $piece): string => match ($piece) {
            self::ANY => '.*', self::ONE => '.', default => $word($piece),
        }, $inner)).($loose ? '' : '$').'/isD';

        return [$build(self::anyWriting(...)).'u', $build(fn (string $piece): string => preg_quote($piece, '/'))];
    }

    /**
     * A folded word as an expression that finds it however it is written in the text: a Latin
     * letter with any of its diacritics, in one sign or with the mark apart, and «е» also as «ё».
     */
    private static function anyWriting(string $word): string
    {
        self::$writings ??= collect(self::accents())->filter(fn (string $bare): bool => strlen($bare) === 1)
            ->groupBy(fn (string $bare): string => $bare, preserveKeys: true)
            ->map(fn ($letters, string $bare): string => '['.$bare.implode('', $letters->keys()->all()).']\p{Mn}*')->all();

        return implode('', array_map(fn (string $sign): string => match (true) {
            isset(self::$writings[$sign]) => self::$writings[$sign],
            $sign >= 'a' && $sign <= 'z' && strlen($sign) === 1 => $sign.'\p{Mn}*',
            $sign === 'е' => '[её]\p{Mn}*',
            default => preg_quote($sign, '/'),
        }, mb_str_split($word)));
    }
}
