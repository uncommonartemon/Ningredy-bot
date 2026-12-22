<?php

namespace Tests\Unit;

use App\Services\Catalog\SearchWord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a person types is found however a card writes it (decision of 2026-12-22). */
class SearchWordTest extends TestCase
{
    /** @return array<string, array{string, string}> typed, written */
    public static function sameWords(): array
    {
        return [
            'one of many' => ['видеокарта', 'Видеокарты'],
            'the kind in Ukrainian' => ['відеокарта', 'Видеокарты'],
            'another letter of the two languages' => ['процесор', 'Процессоры'],
            'two words of a kind' => ['жесткий диск', 'Жёсткие диски'],
            'the same in Ukrainian' => ['жорсткий диск', 'Жорсткі диски'],
            'a case of the name' => ['материнская плата', 'Материнські плати'],
            'whose' => ['ноутбука', 'Ноутбуки'],
            'an apostrophe of the keyboard' => ["пам'ять", 'Оперативна пам’ять'],
            'no apostrophe' => ['память', 'Оперативна пам’ять'],
            'Czech, one of many' => ['notebook', 'Notebooky'],
            'Czech, many for one' => ['notebooky', 'Notebook'],
            'Czech, another case' => ['paměti', 'Operační paměť'],
            'Czech without its signs' => ['graficke karty', 'Grafická karta'],
            'English, many' => ['monitors', 'Gaming monitor'],
            'a Latin name in Cyrillic' => ['самсунг', 'Samsung 990 PRO'],
            'its short name' => ['ссд', '1 TB NVMe SSD'],
            'a Latin name with a long i' => ['айфон 15', 'Apple iPhone 15 Pro'],
            'a maker with the name of a unit' => ['rtx 5070 gigabyte', 'GIGABYTE GeForce RTX 5070 Ti'],
            'the same maker in Cyrillic' => ['5070 гигабайт', 'GIGABYTE GeForce RTX 5070'],
            'the unit in full' => ['512 гигабайт', 'SSD 512 GB'],
            'a model with the name of a unit' => ['rtx 5070 amp', 'ZOTAC GeForce RTX 5070 AMP'],
            'letters with digits in Cyrillic' => ['ддр5', 'DDR5-5600'],
            'letters and digits together' => ['rtx5070', 'GeForce RTX 5070'],
            'letters and digits apart' => ['rtx 5070', 'RTX5070'],
            'apart, and written together' => ['core i7', 'Corei7-4770'],
            'letters apart, and written together' => ['full hd', 'FullHD'],
            'together, and written apart' => ['fullhd', 'Full HD'],
            'without the dot' => ['m2', 'M.2 2280'],
            'without the hyphen' => ['sodimm', 'SO-DIMM'],
            'a short word without the hyphen' => ['wifi', 'Wi-Fi 6E'],
            'another sign' => ['i7 13700', 'Intel Core i7-13700K'],
            'a code without its hyphen' => ['mzv9s1t0b', 'MZ-V9S1T0B/AM'],
            'a part of a code' => ['kf548', 'KF548C38BBK2-16'],
            'a size in another language' => ['16 гб', '16GB'],
            'a size without its space' => ['16gb', '16 GB'],
            'a size of another unit' => ['1000 gb', 'SSD 1 TB'],
            'a decimal comma' => ['3,4 ghz', '3.40 GHz'],
            'a decimal comma without a unit' => ['15,6', '15.6-inch'],
            'inches in Ukrainian' => ['27 дюймів', '27-inch'],
            'inches as a sign' => ['27"', '27 in'],
            'thousands with a space' => ['14 700 MB/s', '14,700 MB/s'],
            'megahertz of a memory' => ['3200 мгц', 'DDR4-3200'],
            'a pack' => ['2x16gb', 'Kit 2 × 16 GB'],
            'two sizes side by side' => ['8/256', '8GB RAM, 256GB'],
            'a word of nothing' => ['для ноутбука', 'Ноутбуки'],
            'a word of one letter that is no name' => ['ноутбук с 16 гб', 'Ноутбуки 16 GB'],
        ];
    }

    #[DataProvider('sameWords')]
    public function test_a_word_is_found_however_the_card_writes_it(string $typed, string $written): void
    {
        $this->assertTrue($this->finds($typed, $written), implode('  ', array_map(fn (SearchWord $word): string => $word->expression, SearchWord::of($typed))));
    }

    /** @return array<string, array{string, string}> typed, written */
    public static function otherWords(): array
    {
        return [
            'a part of a number' => ['6gb', '16GB'],
            'a number inside a code' => ['16', 'Xeon 5416S'],
            'a decimal of another number' => ['5,6', '15.6-inch'],
            'a speed is no size' => ['16 gb', '16 Gb/s'],
            'a short word inside another' => ['hp', 'Graphics card'],
            'a short word inside a code' => ['m2', 'GX5M2B'],
            'an ending away, a beginning of another' => ['herní', 'Ethernet'],
            'a doubled letter that is the word' => ['hdd', 'Full HD'],
            'the same with another word' => ['ssd', 'SD card'],
            'one letter many times' => ['zzzz', 'A dozen'],
            'a sign for a letter' => ['kf_548', 'KFX548'],
            'one word missing' => ['ноутбук 32 гб', 'Ноутбуки 16 GB'],
        ];
    }

    #[DataProvider('otherWords')]
    public function test_a_part_of_something_else_is_not_the_word(string $typed, string $written): void
    {
        $this->assertFalse($this->finds($typed, $written), implode('  ', array_map(fn (SearchWord $word): string => $word->expression, SearchWord::of($typed))));
    }

    public function test_a_text_is_cut_into_the_words_a_person_means(): void
    {
        $typed = fn (string $text): array => array_map(fn (SearchWord $word): string => $word->typed, SearchWord::of($text));

        $this->assertSame(['ssd', '1 тб', 'samsung'], $typed('  ssd, 1 тб  samsung '));
        $this->assertSame(['16gb', '512gb'], $typed('16gb/512gb'));
        // Said twice is said once; a word that says nothing of a product is left out, unless it is all there is.
        $this->assertSame(['ram'], $typed('ram ram'));
        $this->assertSame(['память', 'ноутбука'], $typed('память для ноутбука'));
        $this->assertSame(['для'], $typed('для'));
        // A pasted paragraph is cut; only signs are looked for as they are; nothing is nothing.
        $this->assertCount(8, $typed('one two three four five six seven eight nine ten'));
        $this->assertSame(['%'], $typed('%'));
        $this->assertSame([], $typed("  \u{3164} "));
    }

    /** Nobody types a code by three signs, and such a word is a part of half of the codes of the shop; a size in a code is a size. */
    public function test_a_word_of_three_signs_is_not_looked_for_in_codes(): void
    {
        $code = fn (string $text): array => array_map(fn (SearchWord $word): bool => $word->code, SearchWord::of($text));

        $this->assertSame([true, true, true], $code('pm9a1 mz-v9p 8 gb'));
        $this->assertSame([false, false, false], $code('hp ssd 16'));
    }

    /** What is typed never becomes a broken expression or a slow one. */
    public function test_any_text_makes_an_expression_that_can_be_read(): void
    {
        foreach (['(', '[a', 'a{2}', '\\', 'c++', '.*', '^x$', "a\xffb", '🙂', '16"', '1/2/3', str_repeat('a', 200), str_repeat('ab1', 60), str_repeat('шукає', 40), str_repeat('-', 200), 'процессор'.str_repeat('о', 80)] as $typed) {
            foreach (SearchWord::of($typed) as $word) {
                $this->assertNotFalse(@preg_match("\x01".$word->expression."\x01u", 'Intel Core i7'), $typed);
                // How long an expression the library takes depends on its build, so the length itself is held far from any of them.
                $this->assertLessThan(10000, strlen($word->expression), $typed);
                $started = microtime(true);
                $word->matches(str_repeat('Procesor aaaaaaaa ab1ab1ab1ab1 ', 400));
                $this->assertLessThan(1.0, microtime(true) - $started, $typed);
            }
        }
    }

    /** A pasted address, or a cat on the keyboard: the beginning says as much, and the words after it are still words. */
    public function test_a_word_longer_than_any_code_is_looked_for_by_its_beginning(): void
    {
        $this->assertTrue($this->finds('MZVL21T0HCLR-00BL7', 'Samsung PM9A1 MZVL21T0HCLR-00BL7'));
        $this->assertTrue($this->finds('CMH32GX5M2B5600C40K-'.str_repeat('x', 100), 'Corsair CMH32GX5M2B5600C40K-'.str_repeat('x', 20)));
        $this->assertSame([40, 4], array_map(fn (SearchWord $word): int => mb_strlen($word->typed), SearchWord::of(str_repeat('шукає', 30).' ddr5')));
    }

    private function finds(string $typed, string $written): bool
    {
        foreach (SearchWord::of($typed) as $word) {
            if (! $word->matches($written)) {
                return false;
            }
        }

        return true;
    }
}
