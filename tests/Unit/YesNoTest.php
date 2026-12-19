<?php

namespace Tests\Unit;

use App\Services\Catalog\YesNo;
use App\Services\Products\CatalogLocales;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Decision of 2026-12-14: «Да» and «Нет» are not text. A characteristic that says whether a product
 * has a property was kept as free text, and research wrote the answer with a tail of its own every
 * time; each tail was a row of the filter. A value that begins with a yes/no word is that answer,
 * with the rest as its note. Words that only begin like an answer are not one.
 */
class YesNoTest extends TestCase
{
    /** @return array<string, array{string, ?string}> */
    public static function answersWithTheirNotes(): array
    {
        return [
            'a bare yes' => ['Yes', null],
            'any case' => ['YES', null],
            'russian' => ['да', null],
            'russian in capitals' => ['ДА', null],
            'ukrainian' => ['Так', null],
            'czech' => ['ano', null],
            'true' => ['True', null],
            'surrounded by spaces' => ["  yes \u{00A0}", null],
            'a final full stop' => ['Yes.', null],
            'a comma and nothing after it' => ['Yes,', null],
            'a comma' => ['Yes, XMP 3.0', 'XMP 3.0'],
            'a comma and a longer note' => ['Yes, Intel XMP 3.0', 'Intel XMP 3.0'],
            'brackets inside the note stay' => ['Yes, ECC (80-bit)', 'ECC (80-bit)'],
            'a semicolon' => ['Yes; five customizable RGB zones', 'five customizable RGB zones'],
            'a semicolon inside the note' => ['Yes, XMP 3.0; AMD EXPO supported', 'XMP 3.0; AMD EXPO supported'],
            'a colon' => ['Yes: 2 zones', '2 zones'],
            'a bracket' => ['Yes (registered)', 'registered'],
            'a bracket after spaces' => ['Yes   (registered)', 'registered'],
            'a square bracket' => ['Yes [ARGB]', 'ARGB'],
            'a bracket that closes before the end' => ['Yes (ECC) on server boards', '(ECC) on server boards'],
            'an em dash' => ['Yes — ARGB light bar', 'ARGB light bar'],
            'an em dash without spaces' => ['Yes—RGB halo', 'RGB halo'],
            'an en dash' => ['Yes – RGB halo', 'RGB halo'],
            'a hyphen with a space before it' => ['Yes - with RGB', 'with RGB'],
            'a hyphen with a space before it only' => ['Yes -RGB', 'RGB'],
            'a note in brackets after a comma' => ['Yes, (with RGB)', 'with RGB'],
            'a note on several lines' => ["Yes, ARGB\nfront and rear", "ARGB\nfront and rear"],
            'a colon and nothing after it' => ['Yes:', null],
            'a space that does not break before a bracket' => ["Yes\u{00A0}(registered)", 'registered'],
            'a tab before a bracket' => ["Yes\t(registered)", 'registered'],
            'czech with a dash' => ['Ano – podsvícení RGB', 'podsvícení RGB'],
            'ukrainian with a note' => ['Так, RGB', 'RGB'],
        ];
    }

    /** @return array<string, array{string, ?string}> */
    public static function noesWithTheirNotes(): array
    {
        return [
            'a bare no' => ['No', null],
            'russian' => ['Нет', null],
            'ukrainian in capitals' => ['НІ', null],
            'ukrainian' => ['ні', null],
            'czech' => ['Ne', null],
            'false' => ['FALSE', null],
            'a bracket' => ['No (non-ECC)', 'non-ECC'],
            'a bracket in another case' => ['No (Unbuffered)', 'Unbuffered'],
            'a comma' => ['No, non-ECC', 'non-ECC'],
            'an em dash' => ['No — unbuffered', 'unbuffered'],
            'a russian note' => ['Нет, без подсветки', 'без подсветки'],
            'a final full stop in czech' => ['Ne.', null],
            'a final full stop in russian' => ['Нет.', null],
            'a semicolon' => ['No; uses system memory', 'uses system memory'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function notAnswers(): array
    {
        return [
            'an operating system that is not there' => ['No OS'],
            'a hyphen without a space before it' => ['No-Frost'],
            'none' => ['None'],
            'not applicable' => ['N/A'],
            'not supported' => ['Not supported'],
            'no data' => ['Нет данных'],
            'both words' => ['Yes/No'],
            'a brand' => ['Nokia'],
            'a word that begins like no' => ['Non-ECC'],
            'on-die' => ['On-die ECC'],
            'a word that begins like ne' => ['Network'],
            'a word that begins like yes' => ['Yesterday'],
            'a word that begins like da' => ['Данные'],
            'a word after the answer without a sign' => ['Yes ECC'],
            'a full stop that is not final' => ['No. 5'],
            'a number one' => ['1'],
            'a number zero' => ['0'],
            'empty' => [''],
            'only spaces' => ['   '],
            'the word inside a value' => ['ECC: yes'],
            'a slash' => ['Yes / No'],
            'an exclamation' => ['Yes!'],
            'a hyphen right after the word' => ['Yes-RGB'],
            'a full stop with a number after it' => ['No.1'],
            'a display technology' => ['True Tone'],
            'a word that begins like ano' => ['Anodized aluminium'],
            'a word that begins like tak' => ['Також'],
            'a word that begins like ni' => ['Ніж'],
        ];
    }

    #[DataProvider('answersWithTheirNotes')]
    public function test_a_value_that_begins_with_yes_is_a_yes_with_its_note(string $value, ?string $note): void
    {
        $this->assertTrue(YesNo::read($value));
        $this->assertSame($note, YesNo::note($value));
        $this->assertSame($note === null, YesNo::bare($value));
        $this->assertSame(YesNo::YES, YesNo::cell(mb_strtolower($value)));
    }

    #[DataProvider('noesWithTheirNotes')]
    public function test_a_value_that_begins_with_no_is_a_no_with_its_note(string $value, ?string $note): void
    {
        $this->assertFalse(YesNo::read($value));
        $this->assertSame($note, YesNo::note($value));
        $this->assertSame($note === null, YesNo::bare($value));
        $this->assertSame(YesNo::NO, YesNo::cell(mb_strtolower($value)));
    }

    #[DataProvider('notAnswers')]
    public function test_words_that_only_begin_like_an_answer_are_not_one(string $value): void
    {
        $this->assertNull(YesNo::read($value));
        $this->assertNull(YesNo::note($value));
        $this->assertFalse(YesNo::bare($value));
        // A filter's value that is no answer is its own cell.
        $this->assertSame($value, YesNo::cell($value));
    }

    public function test_a_one_and_a_zero_are_an_answer_only_of_a_yes_no_characteristic(): void
    {
        // «Number of slots: 1» is a number, never «Да».
        $this->assertNull(YesNo::read('1'));
        $this->assertTrue(YesNo::read('1', digits: true));
        $this->assertFalse(YesNo::read(' 0 ', digits: true));
        $this->assertTrue(YesNo::bare('1', digits: true));
        // Only the whole value: «0,5» is a number even there.
        $this->assertNull(YesNo::read('0,5', digits: true));
        $this->assertNull(YesNo::read('1.5', digits: true));
        // The words still read with digits allowed.
        $this->assertTrue(YesNo::read('Yes, XMP 3.0', digits: true));
    }

    public function test_the_words_of_an_answer_come_from_its_own_table_in_every_language(): void
    {
        $this->assertSame(['Yes', 'No'], [YesNo::word(true, 'en'), YesNo::word(false, 'en')]);
        $this->assertSame(['Да', 'Нет'], [YesNo::word(true, 'ru'), YesNo::word(false, 'ru')]);
        $this->assertSame(['Так', 'Ні'], [YesNo::word(true, 'uk'), YesNo::word(false, 'uk')]);
        $this->assertSame(['Ano', 'Ne'], [YesNo::word(true, 'cs'), YesNo::word(false, 'cs')]);
        // A language the table does not know reads the catalog's own text.
        $this->assertSame('No', YesNo::word(false, 'de'));
        // The admin's dictionary also has «Нет», and there it means «not in stock»: never taken from there.
        app()->setLocale('cs');
        $this->assertSame('Ne', YesNo::word(false, 'cs'));
        $this->assertNotSame(__('Нет'), YesNo::word(false, 'cs'));

        $this->assertSame(array_keys(CatalogLocales::TRANSLATION_OPTIONS), array_keys(YesNo::translations(true)));
        $this->assertSame(['cs' => 'Ano', 'uk' => 'Так', 'ru' => 'Да'], YesNo::translations(true));
        $this->assertSame(['cs' => 'Ne', 'uk' => 'Ні', 'ru' => 'Нет'], YesNo::translations(false));
    }

    public function test_the_cells_of_a_filter(): void
    {
        $this->assertSame(['yes', 'no'], [YesNo::key(true), YesNo::key(false)]);
        $this->assertSame([true, false, null, null], [YesNo::ofKey('yes'), YesNo::ofKey('no'), YesNo::ofKey('no (unbuffered)'), YesNo::ofKey(null)]);
        // A filter kept from before the rule names an old spelling: it stands for the answer's cell now.
        $this->assertSame('no', YesNo::cell('no (unbuffered)'));
        $this->assertSame('yes', YesNo::cell('yes, xmp 3.0'));
        $this->assertSame('ddr4', YesNo::cell('ddr4'));
    }

    public function test_an_answer_is_written_with_a_note_that_reads_back(): void
    {
        $this->assertSame('Yes (XMP 3.0)', YesNo::noted(true, 'XMP 3.0'));
        $this->assertSame('No (Non-ECC)', YesNo::noted(false, 'Non-ECC'));
        $this->assertSame('Ne (bez ECC)', YesNo::noted(false, 'bez ECC', 'cs'));
        foreach (['XMP 3.0', 'Non-ECC', 'RGB (ARGB)', 'Ano, ECC'] as $note) {
            $this->assertTrue(YesNo::read(YesNo::noted(true, $note)));
            $this->assertSame($note, YesNo::note(YesNo::noted(true, $note)));
        }
    }
}
