<?php

namespace Tests\Feature;

use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\CatalogFacetBuilder;
use App\Services\Catalog\CatalogFilterQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Decision of 2026-12-02: the storefront's search reads what a buyer types as words. It used to
 * look for the whole text as one phrase inside one field, so «thinkpad lenovo» found nothing next
 * to «Lenovo ThinkPad», and it looked into the description, so a product came up for any word its
 * text happened to mention.
 */
class StorefrontSearchWordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_buyer_finds_a_product_by_words_in_any_order_and_any_case(): void
    {
        ['laptop' => $laptop, 'memory' => $memory] = $this->catalog();
        $found = fn (string $search): array => collect($this->get('/catalog?search='.urlencode($search))->assertOk()
            ->viewData('page')['props']['products']['data'])->pluck('id')->sort()->values()->all();

        // The words of the name in another order, the brand, the model.
        $this->assertSame([$laptop->id], $found('thinkpad lenovo'));
        $this->assertSame([$laptop->id], $found('T14 LENOVO gen'));
        $this->assertSame([$laptop->id], $found('21ah00'));
        // A characteristic, also typed without its space; the category in the buyer's language, without diacritics.
        $this->assertSame([$laptop->id], $found('lenovo 16gb'));
        $this->assertSame([$laptop->id], $found('ryzen'));
        $this->assertSame([$memory->id], $found('operacni pamet'));
        $this->assertSame([$memory->id], $found('ОПЕРАТИВНА'));
        // Every word must be somewhere.
        $this->assertSame([], $found('thinkpad kingston'));
        // The description is not searched; «_» and «%» are signs.
        $this->assertSame([], $found('bezels'));
        $this->assertSame([$memory->id], $found('kf_548'));
        $this->assertSame([], $found('kfx548'));
        $this->assertSame([], $found('%'));
    }

    /**
     * Decision of 2026-12-02: «ddr3» brought up processors, because a processor's characteristics
     * name the memory it supports. A characteristic names a product only when its card shows it
     * first: those say what the product is, the rest what it works with.
     */
    public function test_a_characteristic_names_a_product_only_when_its_card_shows_it(): void
    {
        ['laptop' => $laptop, 'memory' => $memory] = $this->catalog();
        $type = AttributeDefinition::query()->updateOrCreate(['key' => 'memory_type'], ['label' => 'Тип памяти', 'data_type' => 'text']);
        $processor = Product::query()->create(['title' => 'Intel Core i7-4770', 'category_id' => Category::query()->where('slug', 'cpu')->firstOrFail()->id,
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now(), 'card_attribute_keys' => ['core_count', 'socket']]);
        $processor->variants()->create(['condition' => 'used', 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true, 'price' => 900]);
        AttributeValue::query()->create(['attribute_definition_id' => $type->id, 'product_id' => $processor->id, 'value' => 'DDR3-1333/1600']);
        AttributeValue::query()->create(['attribute_definition_id' => $type->id, 'product_id' => $memory->id, 'value' => 'DDR5']);
        AttributeValue::query()->create(['attribute_definition_id' => $type->id, 'product_variant_id' => $laptop->variants()->firstOrFail()->id, 'value' => 'DDR5 SO-DIMM']);
        $memory->update(['card_attribute_keys' => ['ram', 'memory_type']]);
        $laptop->update(['card_attribute_keys' => ['cpu', 'ram']]);
        $found = fn (string $search): array => collect($this->get('/catalog?search='.urlencode($search))->assertOk()
            ->viewData('page')['props']['products']['data'])->pluck('id')->sort()->values()->all();

        // The processor supports that memory; it is not that memory.
        $this->assertSame([], $found('ddr3'));
        $this->getJson('/search/suggest?q=ddr3')->assertOk()->assertJsonPath('total', 0);
        // The memory module's card shows its type; the laptop's card does not show its memory's type.
        $this->assertSame([$memory->id], $found('ddr5'));
        $this->assertSame([], $found('so-dimm'));
        // What the laptop's card shows still names it, a characteristic of the product or of a configuration.
        $this->assertSame([$laptop->id], $found('ryzen 16gb'));
        // The processor is found by what it is.
        $this->assertSame([$processor->id], $found('i7-4770'));

        // A card nobody has chosen yet is read whole, so the product can be found meanwhile.
        $processor->update(['card_attribute_keys' => null]);
        $this->assertSame([$processor->id], $found('ddr3'));
        $processor->update(['card_attribute_keys' => []]);
        $this->assertSame([$processor->id], $found('ddr3'));
    }

    /** With words typed, the tiles say where they were found and carry the words into the kind. */
    public function test_the_tiles_of_a_search_count_what_it_found_in_each_kind(): void
    {
        ['laptop' => $laptop, 'memory' => $memory] = $this->catalog();
        $second = Product::query()->create(['title' => 'Kingston ValueRAM 8 GB DDR4', 'category_id' => $memory->category_id, 'brand_id' => $memory->brand_id,
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);
        $second->variants()->create(['condition' => 'new', 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true, 'price' => 500]);
        $tiles = fn (string $query): array => collect($this->get('/catalog'.$query)->assertOk()->viewData('page')['props']['facets']['tiles'])
            ->pluck('count', 'slug')->all();

        // Without words: the whole shop, as before.
        $this->assertSame(1, $tiles('')['laptops']);
        // With words: only where they were found, with the number found; one place alone is still named.
        $this->assertSame(['ram' => 2], $tiles('?search=kingston'));
        $this->assertSame(['ram' => 1], $tiles('?search=ddr5'));
        $this->assertSame([], $tiles('?search=nothing-like-this'));
    }

    /**
     * Decision of 2026-12-05: a page of the catalog asked the typed words once for the list and
     * once more for every section of its filters, and a search took twenty times as long as the
     * catalog. The words are now looked up once; the counts read what they found and stay the same.
     */
    public function test_the_words_are_looked_up_once_however_many_filters_the_page_counts(): void
    {
        ['laptop' => $laptop, 'memory' => $memory] = $this->catalog();
        $searches = 0;
        DB::listen(function ($query) use (&$searches): void {
            // The search reads names through «regexp»; nothing else on the page does.
            $searches += str_contains(strtolower($query->sql), ' regexp ') ? 1 : 0;
        });
        $page = $this->get('/catalog?search=kingston')->assertOk()->viewData('page')['props'];

        $this->assertSame([$memory->id], collect($page['products']['data'])->pluck('id')->all());
        $this->assertSame(1, $page['products']['total']);
        $this->assertNotEmpty($page['facets']['columns']);
        // Once for the list, once for its filters; never once per section.
        $this->assertGreaterThanOrEqual(1, $searches);
        $this->assertLessThanOrEqual(2, $searches);
        // What the words found is for the queries: it never reaches the page or its address.
        $this->assertArrayNotHasKey(CatalogFilterQuery::FOUND, $page['filters']);
        $this->assertStringNotContainsString(CatalogFilterQuery::FOUND, json_encode($page));
    }

    /**
     * Decision of 2026-12-05: a ticked characteristic was read again for every section of the
     * filters, as the words were; it is looked up once too, and the counts stay what they find.
     */
    public function test_a_ticked_characteristic_is_looked_up_once(): void
    {
        ['laptop' => $laptop] = $this->catalog();
        $lookups = 0;
        DB::listen(function ($query) use (&$lookups): void {
            $lookups += str_contains($query->sql, '"normalized_value" in (') ? 1 : 0;
        });
        $page = $this->get('/catalog?'.http_build_query(['attributes' => ['ram' => ['16 gb']]]))->assertOk()->viewData('page')['props'];

        $this->assertSame([$laptop->id], collect($page['products']['data'])->pluck('id')->all());
        $this->assertLessThanOrEqual(2, $lookups);
        $this->assertStringNotContainsString(CatalogFilterQuery::FOUND_BY_ATTRIBUTE, json_encode($page));
    }

    /**
     * Decision of 2026-12-05: a buyer types the name read on the card, and the card names the
     * product in the buyer's language; the search read only the name the bot stored.
     */
    public function test_a_product_is_found_by_its_name_in_each_language_of_the_catalog(): void
    {
        ['laptop' => $laptop, 'memory' => $memory] = $this->catalog();
        $memory->update(['translations' => ['cs' => ['title' => 'Paměťová sada Kingston Fury Beast', 'description' => 'Stolní počítač'],
            'uk' => ['title' => 'Комплект пам’яті Kingston Fury Beast']]]);
        $found = fn (string $search): array => collect($this->get('/catalog?search='.urlencode($search))->assertOk()
            ->viewData('page')['props']['products']['data'])->pluck('id')->all();

        $this->assertSame([$memory->id], $found('paměťová sada'));
        $this->assertSame([$memory->id], $found('pametova sada kingston'));
        $this->assertSame([$memory->id], $found('КОМПЛЕКТ ПАМ’ЯТІ'));
        // The translated description is still not read.
        $this->assertSame([], $found('stolní počítač'));
        $this->getJson('/search/suggest?q='.urlencode('pametova sada'))->assertOk()->assertJsonPath('items.0.id', $memory->id);
    }

    /**
     * Decision of 2026-12-22: people type as they speak - a kind in the singular and in the language of their keyboard, a
     * size with the unit of their language and a decimal comma - and the cards are written another way. A buyer who typed
     * so found nothing, while «6gb» found every «16GB».
     */
    public function test_a_buyer_finds_a_product_by_words_as_people_type_them(): void
    {
        ['laptop' => $laptop, 'memory' => $memory] = $this->catalog();
        $laptop->update(['title' => 'Lenovo ThinkPad T14 Gen 3, 14-inch, Core Ultra 5']);
        $memory->update(['title' => 'Kingston Fury Beast 64GB (2 x 32GB) DDR5-6000 SO-DIMM']);
        $laptop->category->translations()->updateOrCreate(['locale' => 'uk'], ['name' => 'Ноутбуки']);
        $found = fn (string $search): array => collect($this->get('/catalog?search='.urlencode($search))->assertOk()
            ->viewData('page')['props']['products']['data'])->pluck('id')->sort()->values()->all();

        foreach (['ноутбук', 'ноутбука lenovo', 'ноутбук 16 гб', '14 дюймів', '14"', '14 palců', 'леново', 'core ultra5'] as $words) {
            $this->assertSame([$laptop->id], $found($words), $words);
        }
        foreach (['оперативная память', "оперативна пам'ять", 'paměti', 'ram', '64 гб', '64gb ddr5', '6000 мгц', '6000mhz', 'ддр5', 'sodimm', '2x32', 'для кингстон'] as $words) {
            $this->assertSame([$memory->id], $found($words), $words);
        }
        // A part of another number or word is not the word: «4gb» in «64GB», «24 inch» in «14-inch», «hd» in «thd».
        foreach (['4gb', '6 гб', '24 inch', '600 мгц', 'ad', 'ноутбук 32 гб'] as $words) {
            $this->assertSame([], $found($words), $words);
        }
        $this->getJson('/search/suggest?q='.urlencode('ноутбук 16 гб'))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $laptop->id);
    }

    /**
     * Decision of 2026-12-05: a text longer than the search reads (a pasted name) was refused, and
     * the refusal sent the visitor to the start page without a word. It is cut instead.
     */
    public function test_a_text_longer_than_the_search_reads_is_cut_not_refused(): void
    {
        ['laptop' => $laptop] = $this->catalog();
        $long = 'Lenovo ThinkPad '.str_repeat('x', 300);

        $page = $this->get('/catalog?search='.urlencode($long))->assertOk()->viewData('page')['props'];
        $this->assertSame(CatalogFacetBuilder::SEARCH_LENGTH, mb_strlen($page['filters']['search']));
        $this->assertSame([], $page['products']['data']);
        $this->getJson('/search/suggest?q='.urlencode($long))->assertOk()->assertJsonPath('total', 0);
        // Past what the shop allows at all, the address is still refused.
        $this->get('/catalog?search='.str_repeat('x', 2001))->assertRedirect();
    }

    public function test_suggestions_answer_the_same_words(): void
    {
        ['laptop' => $laptop] = $this->catalog();

        $this->getJson('/search/suggest?q='.urlencode('thinkpad lenovo'))->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $laptop->id);
        $this->getJson('/search/suggest?q=bezels')->assertOk()->assertJsonPath('total', 0);
    }

    /** @return array{laptop: Product, memory: Product} */
    private function catalog(): array
    {
        $category = fn (string $slug): Category => Category::query()->where('slug', $slug)->firstOrFail();
        $category('ram')->translations()->updateOrCreate(['locale' => 'cs'], ['name' => 'Operační paměť']);
        $category('ram')->translations()->updateOrCreate(['locale' => 'uk'], ['name' => 'Оперативна пам’ять']);
        $definition = fn (string $key, string $label): AttributeDefinition => AttributeDefinition::query()
            ->updateOrCreate(['key' => $key], ['label' => $label, 'data_type' => 'text']);
        $product = fn (string $title, string $slug, array $fields = []): Product => Product::query()->create(['title' => $title,
            'category_id' => $category($slug)->id, 'product_type' => 'laptop', 'status' => 'published', 'is_active' => true, 'published_at' => now(), ...$fields]);
        $offer = fn (array $fields): array => ['condition' => 'used', 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock',
            'is_default' => true, 'is_active' => true, ...$fields];

        $laptop = $product('Lenovo ThinkPad T14 Gen 3', 'laptops', ['model' => '21AH00CTCK', 'description' => 'Thin bezels and a quiet fan.',
            'brand_id' => Brand::query()->firstOrCreate(['slug' => 'lenovo'], ['name' => 'Lenovo'])->id]);
        $main = $laptop->variants()->create($offer(['sku' => 'T14-MAIN', 'price' => 18990]));
        AttributeValue::query()->create(['attribute_definition_id' => $definition('cpu', 'Процессор')->id, 'product_id' => $laptop->id, 'value' => 'AMD Ryzen 5 PRO 6650U']);
        AttributeValue::query()->create(['attribute_definition_id' => $definition('ram', 'Оперативная память')->id, 'product_variant_id' => $main->id, 'value' => '16 GB']);

        $memory = $product('Kingston Fury Beast 32 GB DDR5', 'ram', ['brand_id' => Brand::query()->firstOrCreate(['slug' => 'kingston'], ['name' => 'Kingston'])->id]);
        $memory->variants()->create($offer(['sku' => 'KF_548C38', 'price' => 2490]));

        return ['laptop' => $laptop, 'memory' => $memory];
    }
}
