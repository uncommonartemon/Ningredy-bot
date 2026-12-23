<?php

namespace Tests\Unit;

use App\Services\Catalog\LocalNumbers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Decision of 2026-12-17: numbers inside a text are shown the way its reader writes them. The cards' texts are
 * translated with the English signs kept, so a Czech read «Až 14,700 MB/s» as fourteen point seven. The English source
 * decides: a number it writes with thousands commas gets spaces that do not break; a decimal point becomes a comma where
 * the number is a quantity; names and versions keep their point.
 */
class LocalNumbersTest extends TestCase
{
    private const string NBSP = "\u{00A0}";

    /** @return array<string, array{string, string, string, string}> locale, shown text, English source, what the reader sees */
    public static function texts(): array
    {
        $space = self::NBSP;

        return [
            // 1. Thousands the English source writes with commas.
            'czech thousands' => ['cs', 'Až 14,700 MB/s', 'Up to 14,700 MB/s', "Až 14{$space}700 MB/s"],
            'ukrainian thousands' => ['uk', 'До 14,700 МБ/с', 'Up to 14,700 MB/s', "До 14{$space}700 МБ/с"],
            'russian millions' => ['ru', '1,000,000 часов наработки', '1,000,000 hours MTBF', "1{$space}000{$space}000 часов наработки"],
            'thousands before a comma' => ['cs', 'Cena 1,000, ne 2,000', 'Price 1,000, not 2,000', "Cena 1{$space}000, ne 2{$space}000"],
            'a decimal comma of the translation stays' => ['cs', 'Hmotnost 1,5 kg', 'Weight 1.5 kg', 'Hmotnost 1,5 kg'],
            'a decimal comma of three digits stays' => ['uk', 'Вага 1,250 кг', 'Weight 1.250 kg', 'Вага 1,250 кг'],
            // 2. A decimal point of a quantity becomes a comma.
            'a unit after a space' => ['cs', 'Frekvence 3.4 GHz', 'Frequency 3.4 GHz', 'Frekvence 3,4 GHz'],
            'a unit glued' => ['uk', 'Напруга 1.2V', 'Voltage 1.2V', 'Напруга 1,2V'],
            'a unit after a hyphen' => ['cs', '15.6-inch displej', '15.6-inch display', '15,6-inch displej'],
            'a sign' => ['ru', '1.5% APL', '1.5% APL', '1,5% APL'],
            'a chain of a product' => ['cs', 'Rozměry 613.7 × 214.0 × 529.2 mm', 'Dimensions 613.7 × 214.0 × 529.2 mm', 'Rozměry 613,7 × 214,0 × 529,2 mm'],
            'a chain with the letter x' => ['cs', '0.6 x 13.5 x 4.4 cm', '0.6 x 13.5 x 4.4 cm', '0,6 x 13,5 x 4,4 cm'],
            'a chain with a unit in cyrillic' => ['uk', '0.6 x 13.5 x 4.4 см', '0.6 x 13.5 x 4.4 cm', '0,6 x 13,5 x 4,4 см'],
            'a range' => ['ru', '16.9–17.9 мм', '16.9–17.9 mm', '16,9–17,9 мм'],
            'a tolerance' => ['cs', '5.34 ± 0.5 kg', '5.34 ± 0.5 kg', '5,34 ± 0,5 kg'],
            'a choice of bands' => ['cs', '2.4/5/6 GHz', '2.4/5/6 GHz', '2,4/5/6 GHz'],
            'a czech word of the unit' => ['cs', '6.3palcový displej', '6.3-inch display', '6,3palcový displej'],
            'a ukrainian word of the unit' => ['uk', '15.6 дюймів', '15.6 inches', '15,6 дюймів'],
            'a russian word of the unit' => ['ru', '15.6-дюймовый экран', '15.6-inch screen', '15,6-дюймовый экран'],
            'a czech word of a multiplier' => ['cs', '1.75 milionu hodin', '1.75 million hours', '1,75 milionu hodin'],
            'one number a name and another a quantity' => ['cs', 'PCIe 4.0 x4 až 7.0 GB/s', 'PCIe 4.0 x4 up to 7.0 GB/s', 'PCIe 4.0 x4 až 7,0 GB/s'],
            // 3. Names and versions keep their point.
            'pcie' => ['cs', 'PCIe 4.0 x4', 'PCIe 4.0 x4', 'PCIe 4.0 x4'],
            'a czech preposition is no second' => ['cs', 'PCI Express 5.0 s celkem 28 linkami', 'PCI Express 5.0 with 28 lanes in total', 'PCI Express 5.0 s celkem 28 linkami'],
            'usb' => ['uk', 'USB 3.2 Gen 2', 'USB 3.2 Gen 2', 'USB 3.2 Gen 2'],
            'hdmi' => ['ru', 'HDMI 2.1', 'HDMI 2.1', 'HDMI 2.1'],
            'displayport with a letter' => ['cs', 'DisplayPort 1.4a', 'DisplayPort 1.4a', 'DisplayPort 1.4a'],
            'bluetooth' => ['uk', 'Bluetooth 5.4', 'Bluetooth 5.4', 'Bluetooth 5.4'],
            'wi-fi with two letters' => ['cs', '802.11ax', '802.11ax', '802.11ax'],
            'wi-fi with one letter' => ['cs', '802.11g', '802.11g', '802.11g'],
            'nvme' => ['ru', 'NVMe 1.4', 'NVMe 1.4', 'NVMe 1.4'],
            'xmp' => ['cs', 'XMP 3.0', 'XMP 3.0', 'XMP 3.0'],
            'atx' => ['uk', 'ATX 3.1', 'ATX 3.1', 'ATX 3.1'],
            'a revision' => ['cs', 'Rev. 2.0', 'Rev. 2.0', 'Rev. 2.0'],
            'opal' => ['ru', 'TCG Opal 2.02', 'TCG Opal 2.02', 'TCG Opal 2.02'],
            'an aperture' => ['cs', 'f/2.8', 'f/2.8', 'f/2.8'],
            'channels' => ['uk', '7.1-канальний звук', '7.1-channel sound', '7.1-канальний звук'],
            'ethernet' => ['cs', '2.5 Gigabit Ethernet', '2.5 Gigabit Ethernet', '2.5 Gigabit Ethernet'],
            // 4. Three digits after a point may be thousands: changed only as a quantity of the source.
            'thousands written with a point stay' => ['cs', '14.700 hodin', '14,700 hours', '14.700 hodin'],
            'a quantity of the source' => ['cs', 'až 14.700 MB/s', 'up to 14.700 MB/s', 'až 14,700 MB/s'],
            'a version of three digits' => ['cs', 'verze 14.700', 'version 14.700', 'verze 14.700'],
            // 5. A bare number the page glues a unit to.
            'a bare number with its unit' => ['cs', '3.40', '3.40 GHz', '3,40'],
        ];
    }

    #[DataProvider('texts')]
    public function test_numbers_inside_a_text_are_written_as_its_reader_writes_them(string $locale, string $text, string $english, string $expected): void
    {
        $this->assertSame($expected, LocalNumbers::in($text, $english, $locale));
    }

    #[DataProvider('texts')]
    public function test_english_is_never_changed(string $locale, string $text, string $english, string $expected): void
    {
        $this->assertSame($english, LocalNumbers::in($english, $english, 'en'));
    }

    public function test_stored_translations_are_shown_with_the_readers_numbers(): void
    {
        $this->assertEquals(['cs' => 'Až 3,4 GHz', 'uk' => 'До 3,4 GHz'], LocalNumbers::flat(['cs' => 'Až 3.4 GHz', 'uk' => 'До 3.4 GHz'], 'Up to 3.4 GHz'));
        // A translation that is the English text word for word translates nothing: the English stands beside it.
        $this->assertEquals(['en' => '1.59 kg', 'cs' => '1,59 kg', 'uk' => '1,59 kg'], LocalNumbers::flat(['cs' => '1.59 kg', 'uk' => '1.59 kg'], '1.59 kg'));
    }

    public function test_a_text_without_a_translation_gets_one_only_when_its_numbers_change(): void
    {
        // A bare number the page shows with its unit: the translation carries the unit, so the page adds none. The English
        // stands beside it: an English visitor would otherwise read the shop's main language, «3,40 GHz».
        $this->assertEquals(['en' => '3.40 GHz', 'cs' => '3,40 GHz', 'uk' => '3,40 GHz', 'ru' => '3,40 GHz'], LocalNumbers::flat(null, '3.40 GHz'));
        $this->assertSame([], LocalNumbers::flat(null, '16 GB'));
        $this->assertSame([], LocalNumbers::flat([], 'PCIe 4.0 x4'));
    }

    public function test_a_language_without_a_translation_falls_back_as_the_page_does_when_another_has_one(): void
    {
        // The page reads the shop's main language before the English source: an English text must not take its place.
        $this->assertSame(['cs' => 'Frekvence 3,4 GHz'], LocalNumbers::flat(['cs' => 'Frekvence 3.4 GHz'], 'Frequency 3.4 GHz'));
    }

    public function test_a_cards_fields_are_shown_with_the_readers_numbers(): void
    {
        $space = self::NBSP;
        $this->assertSame(['cs' => ['title' => 'Notebook 15,6"', 'description' => "Až 14{$space}700 MB/s"]],
            LocalNumbers::fields(['cs' => ['title' => 'Notebook 15.6"', 'description' => 'Až 14,700 MB/s']],
                ['title' => 'Laptop 15.6"', 'description' => 'Up to 14,700 MB/s']));
        // No language has a translation yet: each gets the English text with its numbers, as the page would show it, and
        // the English its own.
        $made = ['title' => 'SSD 2,5" 1 TB'];
        $this->assertEquals(['en' => ['title' => 'SSD 2.5" 1 TB'], 'cs' => $made, 'uk' => $made, 'ru' => $made],
            LocalNumbers::fields(null, ['title' => 'SSD 2.5" 1 TB', 'description' => 'A drive.']));
        $this->assertSame([], LocalNumbers::fields(null, ['title' => 'Laptop 16 GB', 'description' => null]));
        // The same name in every language: the English visitor's stays as written.
        $this->assertEquals(['en' => ['title' => 'SSD 2.5" 1 TB'], 'cs' => $made], LocalNumbers::fields(['cs' => ['title' => 'SSD 2.5" 1 TB']], ['title' => 'SSD 2.5" 1 TB']));
    }

    public function test_a_card_shown_in_one_language_reads_its_numbers_there(): void
    {
        $translations = ['uk' => ['title' => 'Ноутбук 15.6"']];
        $this->assertSame('Ноутбук 15,6"', LocalNumbers::cardText($translations, 'title', 'Laptop 15.6"', 'uk'));
        $this->assertSame('Laptop 15,6"', LocalNumbers::cardText($translations, 'title', 'Laptop 15.6"', 'cs'));
        $this->assertSame('Laptop 15.6"', LocalNumbers::cardText($translations, 'title', 'Laptop 15.6"', 'en'));
    }
}
