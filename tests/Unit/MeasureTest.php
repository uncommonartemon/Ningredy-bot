<?php

namespace Tests\Unit;

use App\Services\Catalog\Measure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Decision of 2026-12-17: a number is read as a number. A characteristic of the type `number` keeps its value as free
 * text, and research wrote one number in a new way every time; every spelling was a row of the filter, a thousands comma
 * was read as a decimal point and a kit had no number at all. A value that begins with one number is that number, with
 * its unit and an optional note. What is not one number stays a text of its own.
 */
class MeasureTest extends TestCase
{
    /** @return array<string, array{string, string, ?string, string, float, bool}> value, own unit, row's unit, cell, number, bare */
    public static function numbers(): array
    {
        return [
            // One cell for the spellings research wrote.
            'watts' => ['65 W', 'W', null, '65 w', 65, true],
            'watts with words after them' => ['65 W processor base power', 'W', null, '65 w', 65, false],
            'gigahertz' => ['3.4 GHz', 'GHz', null, '3.4 ghz', 3.4, true],
            'gigahertz with a trailing zero' => ['3.40 GHz', 'GHz', null, '3.4 ghz', 3.4, true],
            'a count with a note in brackets' => ['14 (6 performance cores + 8 efficient cores)', '', null, '14', 14, false],
            'a count with a note written otherwise' => ['14 (6 Performance-cores + 8 Efficient-cores)', '', null, '14', 14, false],
            'memory' => ['16 GB', 'GB', null, '16 gb', 16, true],
            'memory with a word after it' => ['16 GB GDDR6', 'GB', null, '16 gb', 16, false],
            'hertz' => ['240 Hz', 'Hz', null, '240 hz', 240, true],
            'hertz glued' => ['240Hz', 'Hz', null, '240 hz', 240, true],
            'a kit' => ['16 GB (2 × 8 GB)', 'GB', null, '16 gb', 16, false],
            'a kit after a dash' => ['16 GB - 2 × 8 GB', 'GB', null, '16 gb', 16, false],
            'a kit with words' => ['48GB kit (2 x 24GB)', 'GB', null, '48 gb', 48, false],
            'words and a sum in brackets' => ['16 GB DDR4 (8 GB onboard + 8 GB SO-DIMM)', 'GB', null, '16 gb', 16, false],
            'words holding a number of no quantity' => ['16 GB soldered DDR5-4800', 'GB', null, '16 gb', 16, false],
            'a drive with words' => ['512 GB M.2 2242 PCIe 4.0 x4 NVMe SSD', 'GB', null, '512 gb', 512, false],
            'a frequency and the next one after a separator' => ['3.4 GHz (Performance-core); 2.5 GHz (Efficient-core)', 'GHz', null, '3.4 ghz', 3.4, false],
            // Thousands, decimals and spaces.
            'a thousands comma' => ['1,200 TBW', 'TB', null, '1200 tb', 1200, true],
            'the same number in the own unit' => ['1,200 TB', 'TB', null, '1200 tb', 1200, true],
            'thousands with a space' => ['1 200 TB', 'TB', null, '1200 tb', 1200, true],
            'thousands with a space that does not break' => ["1\u{00A0}200\u{00A0}TB", 'TB', null, '1200 tb', 1200, true],
            'thousands with a narrow space' => ["1\u{202F}200 TB", 'TB', null, '1200 tb', 1200, true],
            'a decimal comma' => ['15,6', 'inch', null, '15.6 in', 15.6, true],
            'a decimal point' => ['15.6', 'inch', null, '15.6 in', 15.6, true],
            'thousands of a count' => ['6,144', '', null, '6144', 6144, true],
            'a comma after a lone zero is decimal' => ['0,125', '', null, '0.125', 0.125, true],
            'a comma before four digits is decimal' => ['1,2345', '', null, '1.2345', 1.2345, true],
            'a million' => ['1,000,000', '', null, '1000000', 1000000, true],
            'thousands and a decimal point' => ['1,200.5 MB/s', 'MB/s', null, '1200.5 mb/s', 1200.5, true],
            'a final full stop' => ['16 GB.', 'GB', null, '16 gb', 16, true],
            'leading zeros' => ['007', '', null, '7', 7, true],
            // Words that only say «at most», «at least» or «about».
            'up to' => ['Up to 14,700 MB/s', 'MB/s', null, '14700 mb/s', 14700, false],
            'max' => ['max. 65 W', 'W', null, '65 w', 65, false],
            'maximum' => ['Maximum 65 W', 'W', null, '65 w', 65, false],
            'at least' => ['at least 8 GB', 'GB', null, '8 gb', 8, false],
            'approximately' => ['approx. 2.5 kg', 'kg', null, '2.5 kg', 2.5, false],
            'about' => ['about 2.5 kg', 'kg', null, '2.5 kg', 2.5, false],
            'a tilde' => ['~65 W', 'W', null, '65 w', 65, false],
            'almost equal' => ['≈ 65 W', 'W', null, '65 w', 65, false],
            'at most as a sign' => ['≤ 65 W', 'W', null, '65 w', 65, false],
            'russian up to' => ['до 5 ГГц', 'GHz', null, '5 ghz', 5, false],
            'russian not more than' => ['не более 5 Вт', 'W', null, '5 w', 5, false],
            'russian at least' => ['как минимум 8 ГБ', 'GB', null, '8 gb', 8, false],
            'ukrainian at least' => ['щонайменше 8 ГБ', 'GB', null, '8 gb', 8, false],
            'ukrainian about' => ['близько 2,5 кг', 'kg', null, '2.5 kg', 2.5, false],
            'czech up to' => ['až 5 GHz', 'GHz', null, '5 ghz', 5, false],
            'czech up to with two words' => ['až do 5 GHz', 'GHz', null, '5 ghz', 5, false],
            'czech about' => ['přibližně 2,5 kg', 'kg', null, '2.5 kg', 2.5, false],
            // Units: glued, hyphenated, words, signs, Cyrillic, case.
            'glued' => ['16GB', 'GB', null, '16 gb', 16, true],
            'hyphenated' => ['27-inch', 'inch', null, '27 in', 27, true],
            'a word of the unit' => ['15.6 inches', 'inch', null, '15.6 in', 15.6, true],
            'the sign of the inch' => ['15,6″', 'inch', null, '15.6 in', 15.6, true],
            'a quotation mark for the inch' => ['15.6"', 'inch', null, '15.6 in', 15.6, true],
            'russian inches' => ['15,6 дюйма', 'inch', null, '15.6 in', 15.6, true],
            'czech inches' => ['15,6 palce', 'inch', null, '15.6 in', 15.6, true],
            'the inch as written in the cards' => ['27 in', 'inch', null, '27 in', 27, true],
            'the unit written twice' => ['27 in inch', 'inch', null, '27 in', 27, false],
            'the inch before words' => ['15.6 in IPS', 'inch', null, '15.6 in', 15.6, false],
            'a space that does not break before the unit' => ["16\u{00A0}GB", 'GB', null, '16 gb', 16, true],
            'lower case' => ['16 gb', 'GB', null, '16 gb', 16, true],
            'russian in capitals' => ['16 ГБ', 'GB', null, '16 gb', 16, true],
            'russian glued' => ['16гб', 'GB', null, '16 gb', 16, true],
            'russian megahertz' => ['2 400 МГц', 'MHz', null, '2400 mhz', 2400, true],
            'bits' => ['256 bit', 'bit', null, '256 bit', 256, true],
            'bytes per second glued' => ['5100MB/s', 'MB/s', null, '5100 mb/s', 5100, true],
            'bits per second' => ['8 Gb/s', 'Gb/s', null, '8 gbit/s', 8, true],
            'bits per second as gbps' => ['8 Gbps', 'Gb/s', null, '8 gbit/s', 8, true],
            'bytes per second' => ['8 GB/s', 'GB/s', null, '8 gb/s', 8, true],
            'milliwatts in lower case' => ['5 mw', 'W', null, '5 mw', 0.005, true],
            'revolutions in capitals' => ['5,400 RPM', 'rpm', null, '5400 rpm', 5400, true],
            'per cent' => ['95%', '%', null, '95 %', 95, true],
            'degrees' => ['178°', '°', null, '178 °', 178, true],
            'a unit the table does not know, the own one in any case' => ['5 ZONES', 'zones', null, '5 zones', 5, true],
            // Without a unit in the text: the row's, then the characteristic's.
            'the row unit' => ['3.00', 'GHz', 'GHz', '3 ghz', 3, true],
            'the own unit' => ['2400', 'MHz', null, '2400 mhz', 2400, true],
            'the row unit before the own one' => ['512', 'GB', 'MB', '512 mb', 0.5, true],
            // A unit said for the own one (decision of 2026-12-27), with one number however many times it is said.
            'megahertz said for transfers' => ['3200 MHz', 'MT/s', null, '3200 mt/s', 3200, true],
            'megahertz said for transfers with a note' => ['3200 MHz (PC4-25600)', 'MT/s', null, '3200 mt/s', 3200, false],
            'a type that names the same number' => ['2666 MHz (DDR4-2666V; PC4-21300)', 'MT/s', null, '2666 mt/s', 2666, false],
            'a type and a capacity' => ['5600 MHz (DDR5 1024 GB, 1.1 V)', 'MT/s', null, '5600 mt/s', 5600, false],
            'the same number in both units' => ['3200 MHz (3200 MT/s)', 'MT/s', null, '3200 mt/s', 3200, false],
            'the row says megahertz' => ['3200', 'MT/s', 'MHz', '3200 mt/s', 3200, true],
            // Sizes: one unit of the same size is the own one, a capacity is raised up to TB.
            'one terabyte of a characteristic in gigabytes' => ['1 TB', 'GB', null, '1 tb', 1024, true],
            'a thousand gigabytes' => ['1000 GB', 'GB', null, '1 tb', 1024, true],
            'a binary thousand gigabytes' => ['1024 GB', 'GB', null, '1 tb', 1024, true],
            'four binary thousand gigabytes' => ['4,096 GB', 'GB', null, '4 tb', 4096, true],
            'a size that is no whole terabyte' => ['1536 GB', 'GB', null, '1536 gb', 1536, true],
            'megabytes raised to gigabytes' => ['16384 MB', 'GB', null, '16 gb', 16, true],
            'terabytes with a note' => ['2 TB (2,000 GB)', 'GB', null, '2 tb', 2048, false],
            'gigabytes of a characteristic in terabytes' => ['512 GB', 'TB', null, '512 gb', 0.5, true],
            'centimetres of a characteristic in inches' => ['39.62 cm', 'inch', null, '39.62 cm', 15.5984, true],
            // A characteristic without a unit counts a thing: the word after the number names it.
            'cores' => ['10 cores (6 performance cores and 4 efficiency cores)', '', null, '10', 10, false],
            'pins' => ['260-pin', '', null, '260', 260, false],
            'a total' => ['28 total, 24 usable', '', null, '28', 28, false],
            'slots' => ['4 DIMM slots', '', null, '4', 4, false],
            'a word that is an inch elsewhere' => ['28 in total', '', null, '28', 28, false],
            'a note in brackets holding numbers' => ['24 (8 P-cores + 16 E-cores)', '', null, '24', 24, false],
            'a count by the piece' => ['2 pcs', '', null, '2', 2, true],
            'a count by the piece in russian' => ['2 шт', '', null, '2', 2, true],
            'a count whose row names the thing' => ['8', '', 'cores', '8', 8, true],
            'a count whose row says pieces' => ['8', '', 'pcs', '8', 8, true],
        ];
    }

    #[DataProvider('numbers')]
    public function test_a_value_that_begins_with_one_number_is_that_number(string $value, string $own, ?string $row, string $cell, float $number, bool $bare): void
    {
        $reading = Measure::read($value, $row, $own);

        $this->assertNotNull($reading, $value);
        $this->assertSame($cell, $reading['cell']);
        $this->assertEqualsWithDelta($number, $reading['numeric'], 0.0001);
        $this->assertSame($bare, $reading['bare']);
    }

    /** @return array<string, array{string, string}> value, own unit */
    public static function notNumbers(): array
    {
        return [
            'a range with a dash' => ['60–120 Hz', 'Hz'],
            'a range with a hyphen' => ['60-120 Hz', 'Hz'],
            'a range with units on both' => ['3.4 GHz – 4.7 GHz', 'GHz'],
            'a range in words' => ['10 to 20 W', 'W'],
            'a czech range' => ['5 až 10 W', 'W'],
            'a product' => ['2 × 8 GB', 'GB'],
            'a product with a letter x' => ['2x8GB', 'GB'],
            'a product of things' => ['4x M.2', ''],
            'products of things in a sentence' => ['4 × M.2 slots and 4 × SATA 6 Gb/s ports', 'GB'],
            'a sum' => ['8 GB onboard + 8 GB SO-DIMM', 'GB'],
            'a sum of terabytes' => ['1 TB SSD + 2 TB HDD', 'GB'],
            'a sum without units first' => ['8 + 8 GB', 'GB'],
            'a choice' => ['512 GB / 1 TB', 'GB'],
            'a choice in words' => ['512 GB or 1 TB', 'GB'],
            'a code' => ['5600X', ''],
            'a code of a processor' => ['13900K', ''],
            'no number at the start' => ['Shared with system memory', 'GB'],
            'a number later in the text' => ['P-core 2.1 GHz; E-core 1.5 GHz', 'GHz'],
            'a version' => ['1.2.3', ''],
            'two decimal commas' => ['1,200,5', ''],
            'transfers are no hertz' => ['3200 MT/s', 'MHz'],
            'a clock and the transfers' => ['1600 MHz (3200 MT/s)', 'MT/s'],
            'a clock and the type that names the transfers' => ['1600 MHz (DDR4-3200)', 'MT/s'],
            'a clock and the bandwidth of the transfers' => ['1600 MHz (PC4-25600)', 'MT/s'],
            'two numbers in the unit said for the own one' => ['1600 MHz (effective 3200 MHz)', 'MT/s'],
            'a clock in another size of the unit' => ['3200 MHz (1.6 GHz clock)', 'MT/s'],
            'a choice in two units' => ['3200 MT/s / 2933 MHz', 'MT/s'],
            'bits are no bytes' => ['8 Gb/s', 'GB/s'],
            'another quantity' => ['65 W', 'GHz'],
            'a unit of the table beside an own unit it does not know' => ['65 W', 'zones'],
            'a count of two things' => ['8 P-cores + 16 E-cores', ''],
            'a multiplier is no unit' => ['1.5 million hours', 'h'],
            'a choice of numbers without units' => ['16/32', 'GB'],
            'a sum of numbers without units' => ['8 + 8', 'GB'],
            // Where the unit stands is a word that is none of its units: a unit the table does not know, or another thing.
            'a thousand of the own unit' => ['Up to 1,850 KIOPS', 'IOPS'],
            'a longer time than the own unit' => ['5-year limited warranty', 'months'],
            'another thing counted before the quantity' => ['3-cell, 41 Wh', 'Wh'],
            'a name that begins as a unit' => ['4 m.2 slots', ''],
            'an empty value' => ['', 'GB'],
            'a foreign digit' => ['٣ GB', 'GB'],
        ];
    }

    #[DataProvider('notNumbers')]
    public function test_what_is_not_one_number_is_not_read(string $value, string $own): void
    {
        $this->assertNull(Measure::read($value, null, $own), $value);
        $this->assertNull(Measure::cell($value, null, $own));
    }

    /** @return array<string, array{string, string, string, string}> cell, own unit, English, the others */
    public static function labels(): array
    {
        return [
            'thousands' => ['1200 tb', 'TB', '1200 TB', '1200 TB'],
            'four digits stand together' => ['3200 mt/s', 'MT/s', '3200 MT/s', '3200 MT/s'],
            'five digits are parted' => ['25600 mb/s', 'MB/s', '25,600 MB/s', "25\u{00A0}600 MB/s"],
            'a decimal' => ['3.4 ghz', 'GHz', '3.4 GHz', '3,4 GHz'],
            'an inch' => ['15.6 in', 'inch', '15.6 in', '15,6″'],
            'a count' => ['14', '', '14', '14'],
            'a large count' => ['6144', '', '6144', '6144'],
            'a raised capacity' => ['1 tb', 'GB', '1 TB', '1 TB'],
            'bits per second' => ['8 gbit/s', 'Gb/s', '8 Gb/s', '8 Gb/s'],
            'a per cent' => ['95 %', '%', '95%', '95%'],
            'an own unit the table does not know' => ['5 zones', 'Zones', '5 Zones', '5 Zones'],
        ];
    }

    #[DataProvider('labels')]
    public function test_a_row_is_named_by_its_cell_as_each_language_writes_it(string $cell, string $own, string $english, string $others): void
    {
        $this->assertSame($english, Measure::label($cell, 'en', $own));
        foreach (['cs', 'uk', 'ru'] as $locale) {
            $this->assertSame($others, Measure::label($cell, $locale, $own), $locale);
        }
        // English among them: an English visitor's cards fall back to the shop's main language.
        $this->assertSame(['en' => $english, 'cs' => $others, 'uk' => $others, 'ru' => $others], Measure::labels($cell, $own));
    }

    /** The property: whatever language names a row, the name reads back as the row. */
    #[DataProvider('numbers')]
    public function test_the_label_of_a_cell_in_any_language_reads_as_the_cell(string $value, string $own, ?string $row, string $cell, float $number, bool $bare): void
    {
        $this->assertSame($cell, Measure::cell($value, $row, $own));
        foreach (['en', 'cs', 'uk', 'ru'] as $locale) {
            $this->assertSame($cell, Measure::cell(Measure::label($cell, $locale, $own), $row, $own), $locale.': '.Measure::label($cell, $locale, $own));
        }
    }

    /** @return array<string, array{string, string, ?string}> value, own unit, written */
    public static function written(): array
    {
        return [
            'a trailing zero' => ['3.40 GHz', 'GHz', '3.4 GHz'],
            'a cyrillic unit' => ['16гб', 'GB', '16 GB'],
            'a word of the unit' => ['15.6 inches', 'inch', '15.6 in'],
            'a unit said for the own one' => ['3200 MHz', 'MT/s', '3200 MT/s'],
            'a unit of the own size' => ['1,200 TBW', 'TB', '1200 TB'],
            'a raised capacity' => ['1024 GB', 'GB', '1 TB'],
            'a bare number keeps no unit' => ['16', 'GB', '16'],
            'a bare number with a decimal comma' => ['15,6', 'inch', '15.6'],
            'a number with a note keeps its words' => ['16 GB (2 × 8 GB)', 'GB', null],
            'a number with a word before it keeps its words' => ['up to 5 GHz', 'GHz', null],
            'no number' => ['Shared with system memory', 'GB', null],
        ];
    }

    #[DataProvider('written')]
    public function test_a_bare_number_is_written_as_the_catalog_writes_it(string $value, string $own, ?string $expected): void
    {
        $this->assertSame($expected, Measure::written($value, null, $own));
    }

    /** @return array<string, array{string, string, bool, string}> typed, written, found, what is left of the typed text */
    public static function typed(): array
    {
        return [
            'another language' => ['16гб ddr5', '16 GB', true, ' ddr5'],
            'another size of the same' => ['1000 gb', '1TB', true, ''],
            'a size raised' => ['1,2 tb', '1.2 TB', true, ''],
            'a resource of a drive' => ['1200 tb', '1,200 TBW', true, ''],
            'a decimal comma and a zero' => ['3,4 GHz', 'up to 3.40 GHz', true, ''],
            'a word of the unit' => ['27 дюймів ips', '27-inch', true, ' ips'],
            'the unit in full' => ['16 гигабайт ddr5', '16 GB', true, ' ddr5'],
            'a sign of the unit' => ['15,6″', '15.6 inches', true, ''],
            'thousands with a space' => ['14 700 MB/s', '14700 MB/s', true, ''],
            'megahertz for transfers' => ['6000 mhz', '6000 MT/s', true, ''],
            'the speed in the name of a type' => ['3200 мгц', 'DDR4-3200', true, ''],
            'a part of the number' => ['6gb', '16 GB', false, ''],
            'a part of the decimal' => ['6 in', '15.6 in', false, ''],
            'a longer number' => ['16gb', '160 GB', false, ''],
            'a speed for a size' => ['8 gb', '8 GB/s', false, ''],
            'a longer unit' => ['12 gb', '12 GBps', false, ''],
        ];
    }

    #[DataProvider('typed')]
    public function test_a_size_typed_into_a_search_finds_it_however_it_is_written(string $typed, string $written, bool $found, string $rest): void
    {
        $size = Measure::typed($typed);

        $this->assertNotNull($size);
        $this->assertSame($rest, $size['rest']);
        $this->assertSame($found, preg_match('/'.$size['expression'].'/u', $written) === 1, $size['expression']);
    }

    /** What only looks like a size is looked for as words: a name with a number, a pack, two numbers side by side. */
    public function test_what_only_looks_like_a_size_is_not_read_as_one(): void
    {
        foreach (['16', '16g', 'ddr5', '14 s', '2x16gb', '2 ks', '5070 ti', '7 144 hz', '3200 мг', 'm2', '5070 gigabyte', '750 гигабайт', '5070 amp', ''] as $text) {
            $this->assertNull(Measure::typed($text), $text);
        }
    }

    public function test_one_unit_is_recognised_however_it_is_written(): void
    {
        $this->assertTrue(Measure::sameUnit('гб', 'GB'));
        $this->assertTrue(Measure::sameUnit('inches', 'inch'));
        $this->assertTrue(Measure::sameUnit('″', 'in'));
        $this->assertFalse(Measure::sameUnit('Gb/s', 'GB/s'));
        $this->assertTrue(Measure::sameUnit('Zones', 'zones'));
    }

    public function test_a_unit_said_for_another_goes_one_way_and_is_the_same_number_in_a_comparison(): void
    {
        $this->assertSame([true, false], [Measure::saidFor('MHz', 'MT/s'), Measure::saidFor('MT/s', 'MHz')]);
        $this->assertSame(['3200 mt/s', null, null], [Measure::saidAs('3200 MHz'), Measure::saidAs('3200 MT/s'), Measure::saidAs('3200')]);
        $this->assertTrue(Measure::saidAlike('3200 MT/s (CL22)', '3200 MHz'));
        foreach ([['2933 MT/s', '3200 MHz'], ['3200 MHz', '3200 MT/s'], ['1600 MT/s', '1600 MHz (DDR4-3200)'], ['up to 3400 MHz', '3.4 GHz'], ['3.4 GHZ', '3.4 GHz']] as [$value, $published]) {
            $this->assertFalse(Measure::saidAlike($value, $published), $value);
        }
        // A quotation keeps its page's words: either unit, or the speed in the name of the type; never a part of a number.
        foreach (['3200 MHz', 'DDR4-3200 SO-DIMM', '16GB DDR4 3200MT/s', 'PC4-25600', 'DDR4-3200AA', 'PC4-3200AA', 'LPDDR4X-3200', '1600 MHz clock, 3200 MT/s'] as $text) {
            $this->assertTrue(Measure::saidIn('3200 MT/s', $text), $text);
        }
        $this->assertTrue(Measure::saidIn('6000 MT/s', 'DDR5-4800, XMP profile 6000 MHz'));
        foreach (['PC4-21300, 13200 MHz', 'PC2-3200', '1600 MHz', 'DDR4 3200 GB'] as $text) {
            $this->assertFalse(Measure::saidIn('3200 MT/s', $text), $text);
        }
        // Never the other way, and a clock beside its transfers is a clock.
        $this->assertFalse(Measure::saidIn('3200 MHz', 'Data transfer rate 3200 MT/s'));
        $this->assertFalse(Measure::saidIn('2400 MHz', 'DDR4-2400'));
        $this->assertFalse(Measure::saidIn('1600 MT/s', '1600 MHz (DDR4-3200)'));
        $this->assertFalse(Measure::saidIn('1600 MT/s', '1600 MHz clock, 3200 MT/s'));
    }

    public function test_a_quantity_stands_in_a_text_in_any_unit_of_its_kind_when_it_is_exactly_the_same(): void
    {
        foreach ([['1000 GB', 'Capacity: 1 TB'], ['1024 GB', 'Capacity: 1 TB'], ['1920 GB', '1.92 TB'], ['3.4 GHz', '3400 MHz'], ['3400 MHz', 'до 3,4 ГГц'], ['Up to 1.5 kg', '1,500 g']] as [$value, $text]) {
            $this->assertTrue(Measure::saidIn($value, $text), $value);
        }
        foreach ([['3 GHz', '3400 MHz'], ['1000 GB', '10 TB'], ['0.24 kg', '0.53 lb'], ['16 GB', '16 Gb/s'], ['16', '16 GB'], ['16 GB DDR5', '16 GB']] as [$value, $text]) {
            $this->assertFalse(Measure::saidIn($value, $text), $value);
        }
    }

    public function test_the_unit_of_a_bare_number(): void
    {
        $this->assertSame(['W', 'in', 'MT/s'], [Measure::unitOf('450 W'), Measure::unitOf('27-inch'), Measure::unitOf('3200 MT/s')]);
        foreach (['450 W (80 Plus)', '27-inch WOLED', '3', '2 pcs', '60–120 Hz', 'up to 5 W', 'RDIMM'] as $value) {
            $this->assertNull(Measure::unitOf($value), $value);
        }
    }
}
