<?php

namespace Tests\Feature;

use FilesystemIterator;
use Illuminate\Support\Facades\Lang;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * The admin is written in Russian and read in Czech and Ukrainian, the shop's working languages,
 * and in English (decision of 2026-11-27: nothing of the interface stays Russian in them). A text
 * reaches another language only through the dictionary, so these tests read the code itself: a
 * new label without its lines, or a Russian label that bypasses __(), fails here, not on a page
 * nobody opened in Czech.
 */
class AdminTranslationsTest extends TestCase
{
    /** The Localized* base classes pass these properties through __(). */
    private const TRANSLATED_PROPERTIES = ['$navigationLabel', '$navigationGroup', '$title', '$modelLabel', '$pluralModelLabel', '$heading'];

    /** Calls whose Russian arguments are words to recognise in typed text, not labels to show. */
    private const MATCHING_CALLS = ['in_array', 'str_contains', 'contains', 'preg_match', 'str_starts_with', 'mb_stripos'];

    public function test_every_string_passed_to_the_dictionary_has_english_czech_and_ukrainian_lines(): void
    {
        $missing = [];
        foreach ($this->keys() as $key => $where) {
            foreach (['en', 'cs', 'uk'] as $locale) {
                if (! Lang::hasForLocale($key, $locale)) {
                    $missing[] = "{$locale}: {$key} ({$where})";
                }
            }
        }

        $this->assertSame([], $missing);
    }

    public function test_the_admin_code_shows_no_russian_text_past_the_dictionary(): void
    {
        $bypassing = [];
        foreach ($this->phpFiles(['app/Filament']) as $relative => $source) {
            foreach ($this->literals($source) as [$line, $text, $context]) {
                if (preg_match('/\p{Cyrillic}/u', $text) === 1 && $context === 'other') {
                    $bypassing[] = "{$relative}:{$line} {$text}";
                }
            }
        }

        $this->assertSame([], $bypassing);
    }

    public function test_czech_and_ukrainian_lines_are_not_left_in_russian(): void
    {
        $czech = json_decode(file_get_contents(lang_path('cs.json')), true, flags: JSON_THROW_ON_ERROR);
        $ukrainian = json_decode(file_get_contents(lang_path('uk.json')), true, flags: JSON_THROW_ON_ERROR);

        // Czech has no Cyrillic at all; Ukrainian has no ы, э, ъ or ё.
        $this->assertSame([], array_keys(array_filter($czech, fn (string $text): bool => preg_match('/\p{Cyrillic}/u', $text) === 1)));
        $this->assertSame([], array_keys(array_filter($ukrainian, fn (string $text): bool => preg_match('/[ыэъё]/iu', $text) === 1)));
    }

    /**
     * Every literal key the code and the views look up, with the first place it is used.
     *
     * @return array<string, string>
     */
    private function keys(): array
    {
        $keys = [];
        foreach ($this->phpFiles(['app']) as $relative => $source) {
            foreach ($this->literals($source) as [$line, $text, $context]) {
                if ($context === 'key' || $context === 'property' && preg_match('/\p{Cyrillic}/u', $text) === 1) {
                    $keys[$text] ??= "{$relative}:{$line}";
                }
            }
        }
        foreach ($this->files(['resources/views'], '.blade.php') as $relative => $source) {
            preg_match_all('/(?:__|trans|@lang)\(\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")/u', $source, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[1] as [$literal, $offset]) {
                $keys[$this->unquote($literal)] ??= $relative.':'.(substr_count(substr($source, 0, $offset), "\n") + 1);
            }
        }

        // A key built from a prefix ('product-assistant.' . $status) is not a key of its own.
        return array_filter($keys, fn (string $where, string $key): bool => preg_match('/^[a-z0-9_.-]+\.$/', $key) !== 1, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The string literals of a PHP source with where each stands: the key of a __() call, the
     * value of a translated property, a word matched against typed text, or anything else.
     *
     * @return list<array{0: int, 1: string, 2: string}>
     */
    private function literals(string $source): array
    {
        $found = [];
        $calls = [];
        $name = null;
        $previous = null;
        $variable = null;
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if ($token === '(') {
                $calls[] = $name;
                [$name, $previous] = [null, '('];

                continue;
            }
            if ($token === ')') {
                array_pop($calls);
                [$name, $previous] = [null, ')'];

                continue;
            }
            if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                [$name, $previous] = [$token[1], 'name'];

                continue;
            }
            if (is_array($token) && $token[0] === T_VARIABLE) {
                $variable = $token[1];
            }
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $call = end($calls) ?: null;
                $context = match (true) {
                    in_array($call, ['__', 'trans', 'trans_choice'], true) && $previous === '(' => 'key',
                    $previous === '=' && in_array($variable, self::TRANSLATED_PROPERTIES, true) => 'property',
                    in_array($call, self::MATCHING_CALLS, true) => 'matching',
                    default => 'other',
                };
                $found[] = [$token[2], $this->unquote($token[1]), $context];
            }
            $name = null;
            $previous = is_array($token) ? 'token' : $token;
            if ($token === ';') {
                $variable = null;
            }
        }

        return $found;
    }

    private function unquote(string $literal): string
    {
        return $literal[0] === "'"
            ? strtr(substr($literal, 1, -1), ["\\'" => "'", '\\\\' => '\\'])
            : stripcslashes(substr($literal, 1, -1));
    }

    /**
     * @param  list<string>  $directories
     * @return array<string, string>
     */
    private function phpFiles(array $directories): array
    {
        return array_filter($this->files($directories, '.php'), fn (string $source, string $relative): bool => ! str_ends_with($relative, '.blade.php'), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param  list<string>  $directories
     * @return array<string, string> relative path => source
     */
    private function files(array $directories, string $suffix): array
    {
        $files = [];
        foreach ($directories as $directory) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($directory), FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (str_ends_with($file->getFilename(), $suffix)) {
                    $files[str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1))] = (string) file_get_contents($file->getPathname());
                }
            }
        }
        ksort($files);

        return $files;
    }
}
