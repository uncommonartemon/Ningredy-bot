<?php

namespace Tests\Unit;

use App\Services\Catalog\PlainPart;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a part is chosen by is read from the words of its card, and two spellings of one thing are one (decision of 2026-12-28). */
class PlainPartTest extends TestCase
{
    /** @return list<array{string, string, ?string}> */
    public static function written(): array
    {
        return [
            ['memory_type', 'DDR4', 'DDR4'], ['memory_type', 'ddr4 sdram', 'DDR4'], ['memory_type', 'DDR5-5600', 'DDR5'], ['memory_type', 'LPDDR5X', 'LPDDR5X'],
            ['memory_type', 'DDR3L', 'DDR3L'], ['memory_type', 'DDR4 or DDR5', null], ['memory_type', 'PC4-25600', null], ['memory_type', 'DDR-T', null],
            ['socket', 'FCLGA1700', '1700'], ['socket', 'LGA 1151', '1151'], ['socket', 'Intel LGA1700', '1700'], ['socket', 'LGA2011-3', '2011-3'], ['socket', 'am5', 'AM5'],
            ['socket', 'LGA1150 / LGA1151', null], ['socket', 'LGA1150/1151', null], ['socket', 'FP8', null],
            ['form_factor', 'm.2 2280-d2, double-sided', 'M.2 2280'], ['form_factor', 'M.2 22110', 'M.2 22110'], ['form_factor', '2.5 inch', null], ['form_factor', 'M.2 2230/2280', null],
            ['another', 'DDR4', null],
        ];
    }

    #[DataProvider('written')]
    public function test_the_plain_word_is_read_from_what_is_written(string $key, string $written, ?string $word): void
    {
        $this->assertSame($word, PlainPart::word($key, $written));
    }

    /** @return list<array{string, string, string, bool}> */
    public static function cells(): array
    {
        return [
            ['memory_type', 'ddr4 sdram', 'ddr4', true], ['memory_type', 'ddr4', 'ddr5', false], ['memory_type', 'ddr4-2666', 'ddr4-3200', false], ['memory_type', 'ddr4-2666', 'ddr4', false],
            ['socket', 'fclga1700', 'lga 1700', true], ['socket', 'fclga1700', 'fclga1851', false],
            ['form_factor', 'm.2 2230', 'm.2 2230, single-sided', false], ['voltage', '1.2 v', '1.2 v', true], ['voltage', '1.2 v', '1.35 v', false],
            ['module_type', '260-pin so-dimm', 'sodimm', true], ['module_type', '260-pin so-dimm', '262-pin so-dimm', false], ['module_type', 'so-dimm', 'lpcamm2', false],
            ['module_type', '288-pin unbuffered dimm', 'udimm', true], ['module_type', 'udimm', 'cudimm', false], ['module_type', 'udimm', 'dimm', false], ['module_type', 'rdimm', 'lrdimm', false],
        ];
    }

    #[DataProvider('cells')]
    public function test_two_spellings_of_one_thing_are_the_same_and_nothing_else_is(string $key, string $one, string $other, bool $same): void
    {
        $this->assertSame([$same, $same], [PlainPart::same($key, $one, $other), PlainPart::same($key, $other, $one)]);
    }
}
