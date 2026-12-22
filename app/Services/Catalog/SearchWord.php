<?php

namespace App\Services\Catalog;

use App\Services\Support\SqliteUnicode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A word typed into a search of products, as an expression that finds it however a card writes it (decision of
 * 2026-12-22). A word was looked for letter by letter, and the cards are written in English, Czech and Ukrainian while
 * people type as they speak: «видеокарта» did not find «Видеокарты», «512 гб» found nothing, «27 дюймів» neither, and
 * «6gb» found every «16GB». What is one word to a person is one here:
 *
 * - a number with its unit, in any language and notation, however many signs it was typed with (`Measure::typed()`);
 * - a decimal comma and a decimal dot;
 * - letters and digits typed together, apart or with a sign between: «rtx5070», «m2», «sodimm», «8/256»;
 * - a word in any case and number: the endings are taken off as light stemmers do (Dolamic and Savoy; Lucene's Czech and
 *   Russian ones). The rest is looked for inside a text, so an ending taken off too many only finds a little more;
 * - a word Russian and Ukrainian spell with another letter, an apostrophe or a soft sign, a doubled letter;
 * - a Latin name typed in Cyrillic: «ссд», «самсунг», «ртх».
 *
 * The expression is all there is: the database looks with it (`in()`), and the admin says by it what a product was found
 * by (`matches()`). It is written for PCRE and for MySQL's ICU alike.
 */
final readonly class SearchWord
{
    /** As many words as a person types; a pasted paragraph is cut. */
    private const int WORDS = 8;

    /**
     * As many signs as the longest code has, and more. Every letter is an expression of its own, and the library takes no
     * expression of any length: two hundred letters without a space were too many for one of its builds, not for another.
     */
    private const int SIGNS = 40;

    /**
     * Words that say nothing of a product, left out when anything else is typed. A name of a model is none: «PRO», «SE»,
     * the «V» of a notebook, the «A» of a USB plug.
     */
    private const array SAY_NOTHING = ['для', 'на', 'от', 'від', 'до', 'из', 'із', 'или', 'або', 'та', 'и', 'і', 'й', 'а', 'с', 'со', 'з', 'зі', 'в', 'у', 'к',
        'nebo', 'na', 'od', 'for', 'with', 'and', 'the'];

    /** Letters Russian and Ukrainian write one word with: «монитор» and «монітор», «чёрный» and «черный». */
    private const array ALIKE = ['иіїы', 'еєёэ', 'гґ'];

    /** Signs that make no other word of it: «пам'ять» and «память», «материнська» and «материнская», «Wi-Fi». */
    private const string MUTE = '-ьъ\'’ʼ‘`´';

    /** A Cyrillic letter as Latin names have it: the sound, however the name spells it. */
    private const array LATIN = ['кс' => ['x', 'ks', 'cs'], 'ай' => ['i', 'y', 'ai', 'ay', 'aj'], 'а' => ['a'], 'б' => ['b'], 'в' => ['v', 'w'],
        'г' => ['g', 'h'], 'д' => ['d'], 'е' => ['e'], 'ж' => ['zh', 'z', 'j'], 'з' => ['z', 's'], 'и' => ['i', 'y'], 'й' => ['i', 'y', 'j'],
        'к' => ['ck', 'k', 'c'], 'л' => ['l'], 'м' => ['m'], 'н' => ['n'], 'о' => ['o'], 'п' => ['p'], 'р' => ['r'], 'с' => ['s', 'c'],
        'т' => ['th', 't'], 'у' => ['oo', 'ou', 'u', 'w'], 'ф' => ['ph', 'f'], 'х' => ['ch', 'h', 'x'], 'ц' => ['ts', 'c', 'z'], 'ч' => ['ch', 'c'],
        'ш' => ['sh', 's'], 'щ' => ['sch', 's'], 'ю' => ['yu', 'ju', 'u'], 'я' => ['ya', 'ja', 'ia', 'a']];

    /** The endings of cases, numbers and genders, the longest first by way of the shortest stem; four letters stay. */
    private const string CYRILLIC_ENDING = '/^(.{4,}?)(?:иями|іями|ями|ами|[еоіи]го|[еоії]му|[ыиіїе]ми|[аяиыії]х|[оеиыіїая]м|[оеиіїы]в|[еоиыії]й|[аяоеиыую][яею]|[аяоеєиіїыуюйь])$/u';

    private const string LATIN_ENDING = '/^(.{4,}?)(?:atech|etem|atum|[eia]ch|ych|[ei]ho|[eiaoy]mi|[ei]mu|et[ei]|at[ay]|ama|ov[ei]|[eiuay]m|at|es|[ou]s|mi|ou|[aeiouy]|s)$/';

    /**
     * @param  bool  $code  whether it is looked for in codes: nobody types a code by three signs, and half of them hold «am5» or «16»
     * @param  bool  $size  whether it is a number with its unit
     */
    private function __construct(public string $typed, public string $expression, public bool $code, public bool $size = false) {}

    /**
     * The words of what was typed, each once, in the order typed.
     *
     * @param  int  $most  more than a person types where the text is the line of a sticker
     * @return list<self>
     */
    public static function of(string $text, int $most = self::WORDS): array
    {
        // The letters that show nothing are spaces to a person.
        $text = trim((string) preg_replace('/[\s\x{3164}\x{1160}]+/u', ' ', mb_scrub($text)));
        $words = [];
        $rest = $text;
        $previous = '';
        // A sign between two words is no part of either: «ssd, 1 tb», «16gb/512gb».
        while (count($words) < $most && ($rest = (string) preg_replace('/^[^\p{L}\p{N}]+/u', '', $rest)) !== '') {
            $measure = Measure::typed($rest);
            $after = $measure['rest'] ?? (string) preg_replace('/^\S+/u', '', $rest);
            $typed = trim(substr($rest, 0, strlen($rest) - strlen($after)));
            $typed = $measure === null ? (string) preg_replace('/[^\p{L}\p{M}\p{N}]+$/u', '', mb_substr($typed, 0, self::SIGNS)) : $typed;
            $alone = $measure['expression'] ?? self::expression($typed, '');
            $words[$alone] ??= new self($typed, $measure === null ? '(?i)'.self::expression($typed, $previous) : $alone, $measure !== null || mb_strlen($typed) > 3, $measure !== null);
            $previous = $measure === null ? $alone : '';
            $rest = $after;
        }
        if ($words === []) {
            // Only signs: they are looked for as they are.
            $signs = mb_substr($text, 0, self::SIGNS);

            return $text === '' ? [] : [new self($signs, preg_quote($signs, '/'), true)];
        }
        $telling = array_filter($words, fn (self $word): bool => ! in_array(mb_strtolower($word->typed), self::SAY_NOTHING, true));

        return array_values($telling ?: $words);
    }

    /**
     * «One of the columns holds the word.»
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function in(Builder $query, string ...$columns): Builder
    {
        return $query->where(function (Builder $any) use ($columns): void {
            foreach ($columns as $column) {
                $any->orWhereRaw($any->getQuery()->getGrammar()->wrap($any->qualifyColumn($column)).' regexp ?', [$this->expression]);
            }
        });
    }

    public function matches(?string $text): bool
    {
        return SqliteUnicode::regexp($this->expression, $text) === 1;
    }

    /** @param  string  $previous  the expression of the word typed before it, empty when there is none */
    private static function expression(string $typed, string $previous): string
    {
        $word = (string) preg_replace('/(?<=\p{L})[\'’ʼ‘`´](?=\p{L})/u', '', SqliteUnicode::fold($typed));
        if (preg_match('/^([0-9]+)[.,]([0-9]+)$/', $word, $number) === 1) {
            return '(?<![0-9.,])'.$number[1].'[.,]'.$number[2].'(?![0-9])';
        }
        preg_match_all('/[0-9]+|[\p{L}\p{M}]+|[^0-9\p{L}\p{M}]+/u', $word, $runs);
        $runs = $runs[0];
        $last = count($runs) - 1;
        $expression = '';
        foreach ($runs as $at => $run) {
            $before = $runs[$at - 1] ?? '';
            $digits = ctype_digit($run);
            if (! self::isWord($run)) {
                $expression .= match (true) {
                    ! ctype_digit($before) || ! ctype_digit($runs[$at + 1] ?? '') => '[^\p{L}0-9]?',
                    $run === '.' || $run === ',' => '[.,]',
                    // Two sizes side by side: «8/256» is «8GB/256GB» and «8 GB RAM, 256 GB SSD».
                    $run === '/' => '[^0-9]{1,12}',
                    default => '[^\p{L}0-9]?',
                };

                continue;
            }
            // Letters and digits side by side may stand apart: «rtx5070», «m2», «990pro».
            $expression .= $before !== '' && self::isWord($before) ? '[^\p{L}0-9]?' : '';
            $expression .= $at === 0 ? self::beginning($run, $last, $runs[1] ?? '', $previous) : '';
            $expression .= match (true) {
                $digits => $run,
                ($run === 'x' || $run === 'х') && ctype_digit($before) && ctype_digit($runs[$at + 1] ?? '') => '[x×хХ*]',
                default => self::letters($run, $at === $last, $last > 0),
            };
        }

        return $expression;
    }

    /**
     * A short run begins a word or a number: «hp» is not in «graphic», nor «16» in «5416». A letter or two before a number
     * begin a name: «m2» is «M.2» and not a part of the code «GX5M2B», while «x3d» does stand after «9950». Written
     * together with the word typed before it it is found too: «core i7» in «Corei7», «full hd» in «FullHD».
     */
    private static function beginning(string $run, int $last, string $next, string $previous): string
    {
        if (ctype_digit($run)) {
            return strlen($run) <= 3 ? '(?<![0-9])' : '';
        }
        $letters = mb_strlen($run);
        $begins = match (true) {
            $letters > ($last === 0 ? 3 : 2) => '',
            $last === 1 || ($last > 1 && ! self::isWord($next)) => '(?<![\p{L}0-9])',
            default => '(?<!\p{L})',
        };

        return $begins === '' || $previous === '' ? $begins : '(?:'.$begins.'|'.$previous.')';
    }

    private static function isWord(string $run): bool
    {
        return preg_match('/^[0-9\p{L}]/u', $run) === 1;
    }

    /** A run of letters: in Cyrillic, or in the Latin a name is written with; the last run of a word without its ending. */
    private static function letters(string $run, bool $last, bool $ofCode): string
    {
        $cyrillic = preg_match('/\p{Cyrillic}/u', $run) === 1;
        $whole = $cyrillic ? (string) preg_replace('/(?<=.)[ьъ]/u', '', $run) : $run;
        $stem = $last && preg_match($cyrillic ? self::CYRILLIC_ENDING : self::LATIN_ENDING, $run, $match) === 1 ? $match[1] : $run;
        $stem = $cyrillic ? (string) preg_replace('/(?<=.)[ьъ]/u', '', $stem) : $stem;

        // Without its ending a word is looked for where words begin: «herní» is not in «Ethernet».
        return $cyrillic || $whole === $stem ? self::spelled($stem, $cyrillic, $ofCode)
            : '(?:'.self::spelled($whole, false, $ofCode).'|(?<!\p{L})'.self::spelled($stem, false, $ofCode).')';
    }

    private static function spelled(string $letters, bool $cyrillic, bool $ofCode): string
    {
        // A doubled letter is one: «процессор» and «процесор». Where little else is left it is the word: «hdd» is no «HD».
        $single = (string) preg_replace('/(.)\1+/u', '$1', $letters);
        [$letters, $more] = mb_strlen($single) > 2 ? [$single, '+'] : [$letters, ''];
        $signs = mb_str_split($letters);
        // «sodimm» is written «SO-DIMM», «fullhd» «Full HD»; a shorter word, or the letters of a code, may be parted by a
        // hyphen only: «wifi», «mzv9s1t0b».
        $between = count($signs) > 4 ? '[\s-]?' : (count($signs) === 4 || $ofCode ? '-?' : '');
        if (! $cyrillic) {
            return implode($between, array_map(fn (string $sign): string => '(?:'.SqliteUnicode::anyWriting($sign).')'.$more, $signs));
        }
        $own = implode('['.self::MUTE.(count($signs) > 4 ? '\s' : '').']?', array_map(function (string $sign) use ($more): string {
            foreach (self::ALIKE as $alike) {
                if (str_contains($alike, $sign)) {
                    return '['.$alike.']'.$more;
                }
            }

            return preg_quote($sign, '/').$more;
        }, $signs));
        preg_match_all('/кс|ай|./u', strtr($letters, ['і' => 'и', 'ї' => 'и', 'ы' => 'и', 'є' => 'е', 'ё' => 'е', 'э' => 'е', 'ґ' => 'г']), $sounds);
        $latin = implode($between, array_map(fn (string $sound): string => '(?:'.implode('|', array_map(SqliteUnicode::anyWriting(...),
            self::LATIN[$sound] ?? [$sound])).')'.$more, $sounds[0]));

        return '(?:'.$own.'|'.$latin.')';
    }
}
