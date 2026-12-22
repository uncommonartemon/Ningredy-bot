<?php

namespace Tests\Unit;

use App\Services\Catalog\PlainColour;
use App\Services\Products\CatalogLocales;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The colour a buyer looks for is read from the words the maker uses (decision of 2026-12-22). */
class PlainColourTest extends TestCase
{
    /** @return array<string, array{string, list<string>}> */
    public static function writtenColours(): array
    {
        return [
            'a plain one' => ['Black', ['Black']],
            'the British spelling' => ['Arctic Grey', ['Gray']],
            'a finish' => ['Matte black', ['Black']],
            'the maker\'s adjective' => ['Raven Black', ['Black']],
            'a metal beside a colour is a shade of it' => ['Steel Gray', ['Gray']],
            'a metal by itself' => ['Natural Titanium', ['Gray']],
            'a thing that names a colour' => ['Obsidian', ['Black']],
            'the same thing beside a colour' => ['Midnight Blue', ['Blue']],
            'a shade of a plain one' => ['Awesome Lilac', ['Purple']],
            'details after «with» do not count' => ['Matte black with red Viper logo and silver nameplate', ['Black']],
            'details after «с»' => ['Чёрный с красным логотипом', ['Black']],
            'a thing before the details' => ['Aluminium with black keys', ['Silver']],
            'the details alone tell' => ['Body with white stripes', ['White']],
            'two colours' => ['White and black', ['Black', 'White']],
            'two colours, the other way round' => ['Silver and white', ['Silver', 'White']],
            'two colours, one word' => ['Серо-синий', ['Gray', 'Blue']],
            'a gold that is pink' => ['Rose Gold', ['Gold', 'Pink']],
            'Russian' => ['Тёмно-серый', ['Gray']],
            'silver is not grey' => ['серебристый', ['Silver']],
            'Ukrainian' => ['сріблястий', ['Silver']],
            'Ukrainian grey' => ['Сірий', ['Gray']],
            'Czech' => ['Černá matná', ['Black']],
            'Czech red is not black' => ['Červená', ['Red']],
            'a word that only holds another' => ['Infrared', ['Infrared']],
            'a word nobody knows' => ['Chameleon', ['Chameleon']],
            'spaces around' => ['  Aurora ', ['Aurora']],
        ];
    }

    /** @param  list<string>  $rows */
    #[DataProvider('writtenColours')]
    public function test_a_written_colour_stands_under_the_plain_ones_it_names(string $written, array $rows): void
    {
        $this->assertSame($rows, PlainColour::rows($written));
    }

    public function test_every_plain_colour_reads_as_itself_and_is_named_in_every_language_of_the_catalog(): void
    {
        foreach (PlainColour::order() as $colour) {
            $option = PlainColour::option($colour);

            $this->assertSame([$colour], PlainColour::rows($colour), $colour);
            $this->assertSame(array_keys(CatalogLocales::TRANSLATION_OPTIONS), array_keys($option['translations']), $colour);
            $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $option['dot'], $colour);
            foreach ($option['translations'] as $locale => $name) {
                $this->assertSame([$colour], PlainColour::rows($name), "{$colour}: {$locale}");
                $this->assertTrue(PlainColour::isPlain($name), "{$colour}: {$locale}");
            }
        }
        $this->assertNull(PlainColour::option('Luna Grey'));
    }

    public function test_only_the_word_of_a_colour_itself_is_a_plain_one(): void
    {
        $this->assertTrue(PlainColour::isPlain('grey'));
        $this->assertTrue(PlainColour::isPlain(' Серый '));
        $this->assertFalse(PlainColour::isPlain('Luna Grey'));
        $this->assertFalse(PlainColour::isPlain('Obsidian'));
        $this->assertFalse(PlainColour::isPlain('Rose Gold'));
        $this->assertFalse(PlainColour::isPlain('Aurora'));
        $this->assertFalse(PlainColour::isPlain(''));
    }
}
