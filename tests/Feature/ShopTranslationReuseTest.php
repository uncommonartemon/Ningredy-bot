<?php

namespace Tests\Feature;

use App\Ai\Agents\CatalogTranslationAgent;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Products\CatalogTextTranslator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Decision of 2026-12-19: one text has one translation. The translator asked the model about every card by itself, so
 * one value was translated into Czech several ways, each paid for. Before a request, a text the shop has already
 * translated takes that translation - a value from the same text of the same characteristic, a configuration's name or
 * colour from the same text of any configuration: the one used most, of those used equally the oldest, and one that
 * differs from the English text before one that repeats it. Only the rest is asked; nothing translated is changed.
 */
class ShopTranslationReuseTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_a_text_the_shop_has_translated_takes_that_translation_and_only_the_rest_is_asked(): void
    {
        // Older cards: «Unbuffered» in Czech two ways and in Ukrainian once, twice left in English.
        $this->older(['buffered' => ['Unbuffered', ['cs' => 'Nebufferovaná', 'uk' => 'Небуферизована']]]);
        $this->older(['buffered' => ['Unbuffered', ['cs' => 'Bez vyrovnávací paměti', 'uk' => 'Unbuffered']]]);
        $this->older(['buffered' => ['Unbuffered', ['cs' => 'Nebufferovaná', 'uk' => 'Unbuffered']]]);
        // The same words under another characteristic are another text, however often they were translated so.
        foreach (range(1, 3) as $time) {
            $this->older(['registered' => ['Unbuffered', ['cs' => 'Neregistrovaná', 'uk' => 'Нереєстрована']]]);
        }
        // Used equally, the oldest translation wins.
        $this->older(['heat_spreader' => ['Aluminium', ['cs' => 'Hliník']]]);
        $this->older(['heat_spreader' => ['Aluminium', ['cs' => 'Hliníkový']]]);
        $this->older(['xmp_support' => ['Supported', ['cs' => 'Podporováno', 'uk' => 'Підтримується']]]);
        // A configuration's name and colour are found on any configuration.
        $this->older([], ['name' => 'Kit of two', 'color' => 'Midnight blue', 'translations' => [
            'cs' => ['name' => 'Sada dvou', 'color' => 'Půlnoční modrá'], 'uk' => ['name' => 'Набір із двох', 'color' => 'Опівнічний синій']]]);
        $module = $this->product(['buffered' => ['Unbuffered', null], 'profile' => ['Low profile', null], 'heat_spreader' => ['Aluminium', null],
            'xmp_support' => ['Supported', ['cs' => 'Ano, podporuje']]], ['name' => 'Kit of two', 'color' => 'Midnight blue']);
        $asked = $this->translator();

        app(CatalogTextTranslator::class)->translate($module);

        // One request, for what nobody translated yet: the card's own words, a new value, a language a value lacks.
        $this->assertCount(1, $asked->items);
        $this->assertEqualsCanonicalizing([
            'Kingston FURY Beast module '.$this->sequence => ['cs', 'uk'], 'A fast module for work.' => ['cs', 'uk'],
            'Low profile' => ['cs', 'uk'], 'Aluminium' => ['uk'],
        ], collect($asked->items[0])->mapWithKeys(fn (array $item): array => [$item['text'] => $item['locales']])->all());
        $this->assertSame(['cs' => 'Nebufferovaná', 'uk' => 'Небуферизована'], $this->value($module, 'buffered')->translations);
        $this->assertSame(['cs' => 'Hliník', 'uk' => 'UK: Aluminium'], $this->value($module, 'heat_spreader')->translations);
        // A language the value had keeps its own translation; only the lacking one is taken from the shop.
        $this->assertSame(['cs' => 'Ano, podporuje', 'uk' => 'Підтримується'], $this->value($module, 'xmp_support')->translations);
        $this->assertSame(['cs' => 'CS: Low profile', 'uk' => 'UK: Low profile'], $this->value($module, 'profile')->translations);
        $translations = $module->variants()->sole()->translations;
        $this->assertSame(['Sada dvou', 'Půlnoční modrá', 'Набір із двох', 'Опівнічний синій'],
            [$translations['cs']['name'], $translations['cs']['color'], $translations['uk']['name'], $translations['uk']['color']]);
    }

    public function test_a_card_whose_every_text_the_shop_has_translated_makes_no_request(): void
    {
        $this->older(['buffered' => ['Unbuffered', ['cs' => 'Nebufferovaná', 'uk' => 'Небуферизована']]]);
        $this->older(['heat_spreader' => ['Aluminium', ['cs' => 'Hliník', 'uk' => 'Алюміній']]]);
        $module = $this->product(['buffered' => ['Unbuffered', null], 'heat_spreader' => ['Aluminium', null]], [],
            ['cs' => ['title' => 'Modul Kingston FURY Beast', 'description' => 'Rychlý modul do práce.'],
                'uk' => ['title' => 'Модуль Kingston FURY Beast', 'description' => 'Швидкий модуль для роботи.']]);
        CatalogTranslationAgent::fake(fn () => throw new RuntimeException('must not be asked'))->preventStrayPrompts();

        $filled = app(CatalogTextTranslator::class)->translate($module);

        $this->assertGreaterThanOrEqual(4, $filled);
        $this->assertSame(['cs' => 'Nebufferovaná', 'uk' => 'Небуферизована'], $this->value($module, 'buffered')->translations);
        $this->assertSame(['cs' => 'Hliník', 'uk' => 'Алюміній'], $this->value($module, 'heat_spreader')->translations);
    }

    /**
     * An older card of the shop, with its values and their translations.
     *
     * @param  array<string, array{0: string, 1: ?array<string, string>}>  $values  key => [text, translations]
     */
    private function older(array $values, array $variant = []): Product
    {
        return $this->product($values, $variant, ['cs' => ['title' => 'Starší modul', 'description' => 'Starší modul.'],
            'uk' => ['title' => 'Старший модуль', 'description' => 'Старший модуль.']]);
    }

    /** @param  array<string, array{0: string, 1: ?array<string, string>}>  $values  key => [text, translations] */
    private function product(array $values, array $variant = [], ?array $translations = null): Product
    {
        $number = ++$this->sequence;
        $product = Product::query()->create(['title' => 'Kingston FURY Beast module '.$number, 'description' => 'A fast module for work.',
            'category_id' => Category::query()->where('slug', 'ram')->value('id'), 'product_type' => 'component', 'status' => 'published',
            'is_active' => true, 'published_at' => now(), 'translations' => $translations]);
        $product->variants()->create(['name' => ProductVariant::DEFAULT_NAME, 'condition' => 'new', 'currency' => 'CZK', 'price' => 1000,
            'quantity' => 1, 'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true, ...$variant]);
        foreach ($values as $key => [$text, $translated]) {
            $definition = AttributeDefinition::query()->firstOrCreate(['key' => $key], ['label' => ucfirst(str_replace('_', ' ', $key)),
                'data_type' => 'text', 'is_variant' => false]);
            $product->attributes()->create(['attribute_definition_id' => $definition->id, 'value' => $text, 'translations' => $translated]);
        }

        return $product->fresh();
    }

    private function value(Product $product, string $key): AttributeValue
    {
        return AttributeValue::query()->where('product_id', $product->id)
            ->whereHas('definition', fn ($query) => $query->where('key', $key))->sole();
    }

    /** Answers every request with each text marked by its language; returns what was asked. */
    private function translator(): object
    {
        $requests = new class
        {
            /** @var list<list<array<string, mixed>>> */
            public array $items = [];
        };
        CatalogTranslationAgent::fake(function (string $prompt) use ($requests): array {
            $items = json_decode($prompt, true)['items'];
            $requests->items[] = $items;
            $translations = [];
            foreach ($items as $item) {
                foreach ($item['locales'] as $locale) {
                    $translations[] = ['locale' => $locale, 'id' => $item['id'], 'text' => strtoupper($locale).': '.$item['text']];
                }
            }

            return ['translations' => $translations];
        })->preventStrayPrompts();

        return $requests;
    }
}
