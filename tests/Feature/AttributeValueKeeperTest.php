<?php

namespace Tests\Feature;

use App\Ai\Agents\AttributeValueKeeperAgent;
use App\Jobs\FileCharacteristicValues;
use App\Models\AiRun;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\AttributeValueKeeper;
use App\Services\Catalog\CategoryStandard;
use App\Services\Products\CatalogTextTranslator;
use App\Services\Products\ProductDraftWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/**
 * Decision of 2026-12-02: one spelling per value of a characteristic within a category. Cards
 * are written by whoever researched them, so the memory filter offered «8 GB» and «8GB»,
 * «DDR4» and «DDR4 SDRAM» as separate values. The keeper of values joins the spellings that
 * differ in spaces and case by itself and puts the rest to a model, which may only name a
 * value the category already holds.
 */
class AttributeValueKeeperTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_spellings_that_differ_in_spaces_case_and_signs_are_joined_without_a_model(): void
    {
        AttributeValueKeeperAgent::fake(fn () => throw new RuntimeException('must not be asked'))->preventStrayPrompts();
        $spaced = [$this->module(['ram' => '8 GB']), $this->module(['ram' => '8 GB'])];
        $glued = $this->module(['ram' => '8GB']);
        $kit = $this->module(['ram' => '32 GB (2 × 16 GB)']);
        $latin = $this->module(['ram' => '32GB (2 x 16GB)']);
        $other = $this->module(['ram' => '16 GB']);
        // The same spellings on another shelf are that shelf's business.
        $laptop = $this->product('laptops', ['ram' => '8GB']);
        $keeper = app(AttributeValueKeeper::class);

        // Asked only to show: the changes are named and nothing is written.
        $shown = $keeper->fileCategory($this->category('ram'), false, false);
        $this->assertEqualsCanonicalizing([['8GB', '8 GB', 'spelling'], ['32GB (2 x 16GB)', '32 GB (2 × 16 GB)', 'spelling']],
            array_map(fn (array $change): array => [$change['from'], $change['to'], $change['by']], $shown));
        $this->assertSame('8GB', $this->value($glued, 'ram')->value);

        $keeper->fileCategory($this->category('ram'), false, true);

        $this->assertSame(['8 GB', '8 gb'], [$this->value($glued, 'ram')->value, $this->value($glued, 'ram')->normalized_value]);
        // Of two spellings carried equally the fuller one stays.
        $this->assertSame('32 GB (2 × 16 GB)', $this->value($latin, 'ram')->value);
        $this->assertSame('32 GB (2 × 16 GB)', $this->value($kit, 'ram')->value);
        $this->assertSame('16 GB', $this->value($other, 'ram')->value);
        $this->assertSame('8 GB', $this->value($spaced[0], 'ram')->value);
        $this->assertSame('8GB', $this->value($laptop, 'ram')->value);
        $this->assertSame(0, AiRun::query()->count());
        // A second look finds nothing left to join.
        $this->assertSame([], $keeper->fileCategory($this->category('ram'), false, true));
    }

    public function test_the_model_joins_spellings_of_one_fact_and_may_only_name_a_value_the_category_holds(): void
    {
        $prompts = [];
        AttributeValueKeeperAgent::fake(function (string $prompt) use (&$prompts): array {
            $prompts[] = $prompt;

            return ['verdicts' => [
                ['key' => 'memory_type', 'value' => 'DDR4 SDRAM', 'write_as' => 'DDR4', 'reason' => 'The same generation.'],
                ['key' => 'memory_type', 'value' => 'DDR4', 'write_as' => 'DDR4', 'reason' => 'Itself.'],
                // A spelling nobody wrote is no cell: the value stays as it is.
                ['key' => 'memory_type', 'value' => 'DDR5', 'write_as' => 'DDR 5', 'reason' => 'Invented.'],
                ['key' => 'memory_type', 'value' => 'DDR-T', 'write_as' => 'DDR-T', 'reason' => 'Another technology.'],
                // A value that was not asked about, and a characteristic that was not either.
                ['key' => 'memory_type', 'value' => 'DDR3', 'write_as' => 'DDR4', 'reason' => 'Not a candidate.'],
                ['key' => 'voltage', 'value' => '1.2 V', 'write_as' => 'DDR4', 'reason' => 'Not asked.'],
                ['key' => 'buffered', 'value' => 'No (unbuffered)', 'write_as' => 'Unbuffered', 'reason' => 'The same answer.'],
                ['key' => 'buffered', 'value' => 'Unbuffered', 'write_as' => 'Unbuffered', 'reason' => 'Itself.'],
            ]];
        })->preventStrayPrompts();
        app(CategoryStandard::class)->syncForm($this->category('ram'), [
            ['attribute_definition_id' => $this->definition('memory_type')->id, 'example' => 'DDR4 / DDR5', 'is_required' => true],
        ]);
        $plain = [$this->module(['memory_type' => 'DDR4', 'buffered' => 'Unbuffered']), $this->module(['memory_type' => 'DDR4', 'buffered' => 'Unbuffered'])];
        $this->value($plain[0], 'memory_type')->update(['translations' => ['cs' => 'DDR4 (cs)', 'uk' => 'DDR4 (uk)']]);
        $long = $this->module(['memory_type' => 'DDR4 SDRAM', 'buffered' => 'No (unbuffered)']);
        $this->value($long, 'memory_type')->update(['translations' => ['cs' => 'DDR4 SDRAM (cs)']]);
        $this->value($long, 'buffered')->update(['translations' => ['cs' => 'Ne']]);
        $fifth = $this->module(['memory_type' => 'DDR5', 'buffered' => 'Unbuffered']);
        $rare = $this->module(['memory_type' => 'DDR-T']);

        $changes = app(AttributeValueKeeper::class)->fileCategory($this->category('ram'), true, true);

        $this->assertEqualsCanonicalizing([['memory_type', 'DDR4 SDRAM', 'DDR4', 'model'], ['buffered', 'No (unbuffered)', 'Unbuffered', 'model']],
            array_map(fn (array $change): array => [$change['key'], $change['from'], $change['to'], $change['by']], $changes));
        $moved = $this->value($long, 'memory_type');
        $this->assertSame(['DDR4', 'ddr4'], [$moved->value, $moved->normalized_value]);
        // The cell's own translations come along; a cell without any leaves the value to the translator.
        $this->assertSame(['cs' => 'DDR4 (cs)', 'uk' => 'DDR4 (uk)'], $moved->translations);
        $this->assertNull($this->value($long, 'buffered')->translations);
        $this->assertSame('DDR5', $this->value($fifth, 'memory_type')->value);
        $this->assertSame('DDR-T', $this->value($rare, 'memory_type')->value);

        // One request for the category: every characteristic with its cells, the example of its form, the candidates.
        $this->assertCount(1, $prompts);
        $request = json_decode($prompts[0], true);
        $type = collect($request['characteristics'])->firstWhere('key', 'memory_type');
        $this->assertSame('DDR4 / DDR5', $type['example']);
        $this->assertSame(['value' => 'DDR4', 'products' => 2], $type['cells'][0]);
        $this->assertEqualsCanonicalizing(['DDR4', 'DDR4 SDRAM', 'DDR5', 'DDR-T'], $type['candidates']);
        $this->assertSame('completed', AiRun::query()->get()->firstWhere(fn (AiRun $run): bool => ($run->activity['stage'] ?? null) === 'attribute_values')?->status);
    }

    public function test_answers_that_go_round_in_a_circle_leave_the_most_carried_spelling(): void
    {
        AttributeValueKeeperAgent::fake(fn (): array => ['verdicts' => [
            ['key' => 'module_type', 'value' => 'RDIMM', 'write_as' => 'Registered DIMM (RDIMM)', 'reason' => 'Same.'],
            ['key' => 'module_type', 'value' => 'Registered DIMM (RDIMM)', 'write_as' => 'RDIMM', 'reason' => 'Same.'],
            ['key' => 'module_type', 'value' => 'RDIMM (registered DIMM)', 'write_as' => 'Registered DIMM (RDIMM)', 'reason' => 'Same.'],
        ]])->preventStrayPrompts();
        $short = [$this->module(['module_type' => 'RDIMM']), $this->module(['module_type' => 'RDIMM'])];
        $long = $this->module(['module_type' => 'Registered DIMM (RDIMM)']);
        $other = $this->module(['module_type' => 'RDIMM (registered DIMM)']);

        app(AttributeValueKeeper::class)->fileCategory($this->category('ram'), true, true);

        foreach ([...$short, $long, $other] as $module) {
            $this->assertSame('RDIMM', $this->value($module, 'module_type')->value);
        }
    }

    public function test_a_product_just_written_is_asked_about_only_for_values_no_other_product_carries(): void
    {
        $prompts = [];
        AttributeValueKeeperAgent::fake(function (string $prompt) use (&$prompts): array {
            $prompts[] = $prompt;

            return ['verdicts' => [['key' => 'memory_type', 'value' => 'DDR4 SDRAM', 'write_as' => 'DDR4', 'reason' => 'The same generation.']]];
        })->preventStrayPrompts();
        $this->module(['memory_type' => 'DDR4', 'ram' => '8 GB', 'data_rate' => '2666 MT/s', 'buffered' => 'Unbuffered']);
        $this->module(['memory_type' => 'DDR5', 'ram' => '16 GB', 'data_rate' => '4800 MT/s', 'buffered' => 'No (unbuffered)']);
        Queue::fake([FileCharacteristicValues::class]);
        $new = $this->module(['memory_type' => 'DDR4 SDRAM', 'ram' => '8GB', 'data_rate' => '3200 MT/s', 'buffered' => 'Unbuffered']);

        (new FileCharacteristicValues($new->id))->handle(app(AttributeValueKeeper::class), app(CatalogTextTranslator::class));

        $this->assertSame('DDR4', $this->value($new, 'memory_type')->value);
        // A spelling of a value the shelf holds needs no model; a number the shelf has not met is simply new.
        $this->assertSame('8 GB', $this->value($new, 'ram')->value);
        $this->assertSame('3200 MT/s', $this->value($new, 'data_rate')->value);
        $this->assertCount(1, $prompts);
        $request = json_decode($prompts[0], true);
        // Asked about the new product's own value only: what other products carry is their own business.
        $this->assertSame(['memory_type'], array_column($request['characteristics'], 'key'));
        $this->assertSame(['DDR4 SDRAM'], $request['characteristics'][0]['candidates']);

        // A product whose every value is a cell already costs nothing.
        $known = $this->module(['memory_type' => 'DDR5', 'ram' => '16 GB', 'buffered' => 'Unbuffered']);
        (new FileCharacteristicValues($known->id))->handle(app(AttributeValueKeeper::class), app(CatalogTextTranslator::class));
        $this->assertCount(1, $prompts);
    }

    public function test_a_model_that_does_not_answer_leaves_the_values_as_they_were_written(): void
    {
        AttributeValueKeeperAgent::fake(fn () => throw new RuntimeException('provider down'))->preventStrayPrompts();
        $this->module(['memory_type' => 'DDR4', 'ram' => '8 GB']);
        $this->module(['memory_type' => 'DDR5', 'ram' => '16 GB']);
        $new = $this->module(['memory_type' => 'DDR4 SDRAM', 'ram' => '8GB']);

        (new FileCharacteristicValues($new->id))->handle(app(AttributeValueKeeper::class), app(CatalogTextTranslator::class));

        $this->assertSame('DDR4 SDRAM', $this->value($new, 'memory_type')->value);
        // What needs no model is done all the same.
        $this->assertSame('8 GB', $this->value($new, 'ram')->value);
        $this->assertSame('failed', AiRun::query()->latest('id')->value('status'));
        // Asked by hand, the command names the failure instead of reporting a clean shelf.
        $this->artisan('catalog:file-values', ['--model' => true])->assertFailed();
    }

    public function test_the_command_only_shows_until_told_to_write_and_asks_no_model_until_told_to(): void
    {
        AttributeValueKeeperAgent::fake(fn () => throw new RuntimeException('must not be asked'))->preventStrayPrompts();
        $this->module(['ram' => '8 GB']);
        $glued = $this->module(['ram' => '8GB']);
        $this->module(['ram' => '8 GB', 'memory_type' => 'DDR4']);
        $this->module(['memory_type' => 'DDR4 SDRAM']);

        $this->artisan('catalog:file-values')->expectsOutputToContain('Можно свести написаний: 1')->assertSuccessful();
        $this->assertSame('8GB', $this->value($glued, 'ram')->value);

        $this->artisan('catalog:file-values', ['--apply' => true, '--category' => ['ram']])->expectsOutputToContain('Сведено написаний: 1')->assertSuccessful();
        $this->assertSame('8 GB', $this->value($glued, 'ram')->value);
        $this->assertSame(0, AiRun::query()->count());
    }

    public function test_a_card_added_to_is_handed_to_the_keeper_of_values(): void
    {
        Queue::fake([FileCharacteristicValues::class]);
        $module = $this->module(['ram' => '8 GB']);

        app(ProductDraftWorkflow::class)->addSpecifications($module, [['key' => 'memory_type', 'name' => 'Memory type', 'value' => 'DDR4 SDRAM']]);

        Queue::assertPushed(FileCharacteristicValues::class, fn (FileCharacteristicValues $job): bool => $job->productId === $module->id);
    }

    public function test_what_two_spellings_have_in_common(): void
    {
        $tight = AttributeValueKeeper::tight(...);

        $this->assertSame($tight('8 GB'), $tight('8gb'));
        $this->assertSame($tight('32 GB (2 × 16 GB)'), $tight('32GB (2 x 16GB)'));
        $this->assertSame($tight('2 × 16 GB'), $tight('2*16 GB'));
        $this->assertSame($tight('2 × 16 GB'), $tight('2 х 16 GB'));
        $this->assertSame($tight('SO-DIMM'), $tight('so–dimm'));
        // A letter inside a name is not a multiplication sign, and a number is a number.
        $this->assertNotSame($tight('RTX 4060'), $tight('RT× 4060'));
        $this->assertSame('1rx8', $tight('1Rx8'));
        $this->assertNotSame($tight('8 GB'), $tight('16 GB'));
        $this->assertNotSame($tight('260'), $tight('260-pin'));
    }

    private function module(array $values): Product
    {
        return $this->product('ram', $values);
    }

    /** @param  array<string, string>  $values  key => value, written on the product */
    private function product(string $category, array $values): Product
    {
        $number = ++$this->sequence;
        $product = Product::query()->create(['title' => 'Value fixture '.$number, 'category_id' => $this->category($category)->id,
            'product_type' => $category === 'laptops' ? 'laptop' : 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);
        $product->variants()->create(['condition' => 'new', 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock',
            'is_default' => true, 'is_active' => true, 'price' => 1000]);
        foreach ($values as $key => $value) {
            AttributeValue::query()->create(['attribute_definition_id' => $this->definition($key)->id, 'product_id' => $product->id, 'value' => $value]);
        }

        return $product;
    }

    private function definition(string $key): AttributeDefinition
    {
        return AttributeDefinition::query()->firstOrCreate(['key' => $key], ['label' => $key, 'data_type' => 'text', 'is_filterable' => true]);
    }

    private function category(string $slug): Category
    {
        return Category::query()->where('slug', $slug)->firstOrFail();
    }

    private function value(Product $product, string $key): AttributeValue
    {
        return AttributeValue::query()->where('product_id', $product->id)->where('attribute_definition_id', $this->definition($key)->id)->sole();
    }
}
