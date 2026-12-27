<?php

namespace Tests\Unit;

use App\Services\Catalog\TextValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The note of a text, its final round brackets, is no part of its filter row (decision of 2026-12-27). */
class TextValueTest extends TestCase
{
    /** @return array<string, array{string, string, ?string}> value, without the note, the note */
    public static function values(): array
    {
        return [
            'a note' => ['FCLGA1700 (LGA 1700)', 'FCLGA1700', '(LGA 1700)'],
            'several notes' => ['Black (matte) (RAL 9005)', 'Black', '(matte) (RAL 9005)'],
            'brackets in the note' => ['Up to 30 dB (measured (1 m))', 'Up to 30 dB', '(measured (1 m))'],
            'no note' => ['RDIMM', 'RDIMM', null],
            'words after a comma' => ['M.2 2230, single-sided', 'M.2 2230, single-sided', null],
            'words after a semicolon' => ['RDIMM; registered', 'RDIMM; registered', null],
            'words after the bracket' => ['Wi-Fi 6 (802.11ax) and Bluetooth', 'Wi-Fi 6 (802.11ax) and Bluetooth', null],
            'nothing before the bracket' => ['(unknown)', '(unknown)', null],
            'a sign before the bracket' => ['- (unknown)', '- (unknown)', null],
            'a bracket of the word' => ['30 dB(A)', '30 dB(A)', null],
            'a note for each part of a list' => ['HDMI (x1); DP (x2)', 'HDMI (x1); DP (x2)', null],
            'a note of the last part of a list' => ['2 × USB-A; 2 × USB-C (10 Gbps)', '2 × USB-A; 2 × USB-C (10 Gbps)', null],
            'a semicolon in the note' => ['3200 MT/s (DDR4-3200; PC4-25600)', '3200 MT/s', '(DDR4-3200; PC4-25600)'],
            'a bracket nobody closed' => ['RDIMM (registered', 'RDIMM (registered', null],
            'spaces around' => ["  RDIMM\u{00A0}(registered)  ", 'RDIMM', '(registered)'],
        ];
    }

    #[DataProvider('values')]
    public function test_the_final_brackets_are_the_note(string $value, string $bare, ?string $note): void
    {
        $this->assertSame([$bare, $note], [TextValue::bare($value), TextValue::note($value)]);
        $this->assertSame(mb_strtolower($bare), TextValue::cell($value));
        // What an address names is a cell already.
        $this->assertSame(TextValue::cell($value), TextValue::cell(TextValue::cell($value)));
    }

    public function test_the_commas_of_thousands_are_no_part_of_the_cell(): void
    {
        foreach ([
            '5,000 mAh (typical)' => '5000 mah', '5000 mAh' => '5000 mah', 'Up to 1,550,000 IOPS (4K)' => 'up to 1550000 iops',
            '6,144' => '6144', '1,200.5 g' => '1200.5 g', '14,700 and 7,250 MB/s' => '14700 and 7250 mb/s', 'DDR5-5,600' => 'ddr5-5600',
            // No thousands: decimals, lists, words and longer groups.
            '0,125 mm' => '0,125 mm', '1,5 kg' => '1,5 kg', '2.4, 5, 6 GHz' => '2.4, 5, 6 ghz', 'M.2 2230, 2280' => 'm.2 2230, 2280', '1,2000' => '1,2000',
            'A1,200' => 'a1,200', '1,200,30' => '1,200,30', '5 200 W' => '5 200 w',
        ] as $value => $cell) {
            $this->assertSame([$cell, $cell], [TextValue::cell((string) $value), TextValue::cell($cell)], (string) $value);
        }
        // The card's words stay.
        $this->assertSame('5,000 mAh', TextValue::bare('5,000 mAh (typical)'));
        // A number the end of the column cuts to thousands is still the cell of itself.
        $cut = TextValue::cell(str_repeat('я', 249).' 1,2000');
        $this->assertSame($cut, TextValue::cell($cut));
    }

    public function test_the_cell_is_as_long_as_its_column(): void
    {
        $this->assertSame(255, mb_strlen(TextValue::cell(str_repeat('я', 400))));
    }
}
