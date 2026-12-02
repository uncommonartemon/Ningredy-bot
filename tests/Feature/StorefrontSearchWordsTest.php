<?php

namespace Tests\Feature;

use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
