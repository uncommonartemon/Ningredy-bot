<?php

namespace Tests\Unit;

use App\Services\Catalog\TypedCodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which codes of the catalog stand whole in what was typed or read off a sticker. */
class TypedCodesTest extends TestCase
{
    /** @return array<string, array{string, string}> typed, the catalog's code */
    public static function standing(): array
    {
        return [
            'alone' => ['VEUR548G6028K', 'VEUR548G6028K'],
            'in another case' => ['pvs416g320c6k', 'PVS416G320C6K'],
            'among other words' => ['Samsung SSD MZ-V9P1T0BW 1TB', 'MZ-V9P1T0BW'],
            'without its hyphens' => ['mzv9p1t0bw', 'MZ-V9P1T0BW'],
            'with a space the maker prints' => ['16GB 1Rx8 PC5-5600B HMCG78AGBSA095N BA 2341', 'HMCG78AGBSA095N BA'],
            'with a space where the catalog has none' => ['HMCG78AGBSA095N BA', 'HMCG78AGBSA095NBA'],
            'after the name of the field' => ['PN:MTFDKBA480TDZ-1AZ1ZABYY S/N 2231', 'MTFDKBA480TDZ-1AZ1ZABYY'],
            'in brackets' => ['MSI Katana 17 HX (B14WGK-059US)', 'B14WGK-059US'],
            'a model of several words' => ['Intel Core i7-14700 tray', 'Core i7-14700'],
            'a barcode' => ['4711378429640', '4711378429640'],
            'a barcode with the zero its short form lost' => ['0814914025932', '814914025932'],
            'a barcode without the zero the catalog has' => ['814914025932', '0814914025932'],
            'a barcode as it is printed' => ['4 711378 429640', '4711378429640'],
        ];
    }

    #[DataProvider('standing')]
    public function test_a_code_is_found_whatever_signs_part_it(string $typed, string $code): void
    {
        $this->assertSame(['line' => null, 'rest' => null], (new TypedCodes($typed))->standing($code));
    }

    /** @return array<string, array{string, string}> typed, the catalog's code */
    public static function absent(): array
    {
        return [
            'a family a longer code begins with' => ['MZ-V9P1T0BW', 'MZ-V9P'],
            'a longer code of the catalog' => ['MZ-V9P1T0', 'MZ-V9P1T0BW'],
            'the end of another code' => ['XVEUR548G6028K', 'VEUR548G6028K'],
            'a part of a barcode' => ['14711378429640', '4711378429640'],
            'a word without a digit' => ['Kingston FURY Beast', 'FURY Beast'],
            'too short to be a code' => ['SSD 990 PRO', '990'],
            'nothing' => ['SSD', ''],
        ];
    }

    #[DataProvider('absent')]
    public function test_a_part_of_another_code_is_not_the_code(string $typed, string $code): void
    {
        $this->assertNull((new TypedCodes($typed))->standing($code));
    }

    /** @return array<string, array{string, string, ?string}> typed, the catalog's code, how the text has it */
    public static function misread(): array
    {
        return [
            'two signs that change places' => ['32GB 2Rx4 PC4-2400T M393A4K40BB1-CRCQ0 1652', 'M393A4K40BB1-CRC0Q', 'm393a4k40bb1-crcq0'],
            'a letter for a digit' => ['MTABATF1G64AZ-2G6E1', 'MTA8ATF1G64AZ-2G6E1', 'mtabatf1g64az-2g6e1'],
            'without the hyphen too' => ['MZV9PlT0BW', 'MZ-V9P1T0BW', 'mzv9plt0bw'],
            'another sign' => ['MTA9ATF1G64AZ-2G6E1', 'MTA8ATF1G64AZ-2G6E1', null],
            'a sign more' => ['M471A1AG43MB1-CTD', 'M471A4G43MB1-CTD', null],
            'a short code' => ['S7OO', 'S700', null],
            'a number' => ['O814914025932', '1814914025932', null],
        ];
    }

    #[DataProvider('misread')]
    public function test_a_code_read_with_signs_that_look_alike_is_that_code(string $typed, string $code, ?string $read): void
    {
        $this->assertSame($read === null ? null : ['line' => null, 'rest' => null, 'misread' => $read], (new TypedCodes($typed))->standing($code));
    }

    public function test_a_code_a_sign_or_two_away_is_near(): void
    {
        $typed = new TypedCodes('Micron MT8ATF1G64AZ-2G6E1 8GB PC4-2666V DPAM4RG010');

        $this->assertSame([1, 2, null, null], array_map($typed->away(...), ['MTA8ATF1G64AZ-2G6E1', 'MTA8ATF1G64AZ-2G3E1', 'MTA8ATF2G64HZ-3G2R1', 'PC4-2666']));
    }

    /** A sticker joins a lot, a date or a serial to the part number; what is left is named, for a revision is left as well. */
    public function test_a_code_joined_into_a_longer_line_is_told_with_the_rest_of_it(): void
    {
        $this->assertSame(['line' => '9de00441-veur548g6028k', 'rest' => '9de00441'], (new TypedCodes('9DE00441-VEUR548G6028K'))->standing('VEUR548G6028K'));
        $this->assertSame(['line' => 'nx.ksgek.002', 'rest' => 'nx'], (new TypedCodes('Acer NX.KSGEK.002'))->standing('KSGEK.002'));
        $this->assertSame(['line' => 'a1-mz-v9p1t0bw-2301', 'rest' => 'a1 2301'], (new TypedCodes('A1-MZ-V9P1T0BW-2301'))->standing('MZ-V9P1T0BW'));
        // Standing by itself anywhere in the text, it is the code and not a part.
        $this->assertSame(['line' => null, 'rest' => null], (new TypedCodes('9DE00441-VEUR548G6028K VEUR548G6028K'))->standing('VEUR548G6028K'));
    }

    public function test_a_long_text_is_read_in_no_time(): void
    {
        $started = microtime(true);
        $typed = new TypedCodes(str_repeat('MZ-V9P1T0BW 16GB ', 300));

        $this->assertNotNull($typed->standing('MZ-V9P1T0BW'));
        $this->assertLessThan(1.0, microtime(true) - $started);
        $this->assertNull((new TypedCodes(''))->standing('MZ-V9P1T0BW'));
        $this->assertNull((new TypedCodes("\xB1\x31 broken"))->standing(null));
    }
}
