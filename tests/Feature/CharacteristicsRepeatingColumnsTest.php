<?php

namespace Tests\Feature;

use App\Ai\Agents\AttributeKeeperAgent;
use App\Ai\Agents\FormAdvisorAgent;
use App\Ai\Tools\AddProductSpecifications;
use App\Exceptions\CharacteristicRepeatsAColumnException;
use App\Filament\Resources\Categories\Pages\EditCategory;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Support\PastedProductAttributes;
use App\Models\AiRun;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CharacteristicQuestion;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\ProductVariant;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\AttributeDictionary;
use App\Services\Catalog\CatalogCorrections;
use App\Services\Catalog\CategoryStandard;
use App\Services\Catalog\FormProposals;
use App\Services\Catalog\Offers;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use App\Services\Products\ProductDraftWorkflow;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Tools\Request as ToolRequest;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Decision of 2026-12-19: the condition of an offer, the colour of a configuration and the brand of a product are
 * columns the shop keeps itself. Research also wrote them as characteristics, and a used module's card said
 * «Condition: New» beside its offer «Used». The condition is never a characteristic now, and a colour or a brand
 * written as one says what its column says or is not written, whoever writes: the model refuses it, and the paths
 * that bring many values at once leave it out and say why.
 */
class CharacteristicsRepeatingColumnsTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Queue::fake();
        AttributeKeeperAgent::fake(fn () => throw new RuntimeException('must not be asked'))->preventStrayPrompts();
        foreach (['condition' => 'Condition', 'color' => 'Colour', 'brand' => 'Brand'] as $key => $label) {
            AttributeDefinition::query()->firstOrCreate(['key' => $key], ['label' => $label, 'data_type' => 'text', 'is_variant' => false]);
        }
    }

    public function test_the_condition_is_never_a_characteristic_and_a_colour_or_a_brand_says_what_its_column_says(): void
    {
        $kingston = Brand::query()->create(['name' => 'Kingston', 'slug' => 'kingston', 'aliases' => ['Kingston Technology']]);
        $module = $this->product($kingston, 'Black');
        $variant = $module->variants()->sole();

        $this->assertRefused(['product_id' => $module->id], 'condition', 'Used', $this->conditionRefusal());
        $this->assertRefused(['product_variant_id' => $variant->id], 'condition', 'New', $this->conditionRefusal());
        $this->assertRefused(['product_variant_id' => $variant->id], 'color', 'Green PCB',
            __('Цвет «:value» спорит с цветом конфигурации «:column»: цвет хранит сама конфигурация.', ['value' => 'Green PCB', 'column' => 'Black']));
        $this->assertRefused(['product_id' => $module->id], 'brand', 'Samsung',
            __('Бренд «:value» спорит с брендом товара «:column»: бренд хранит сам товар.', ['value' => 'Samsung', 'column' => 'Kingston']));

        // What says the same as the column stands, in any letter case and under any spelling of the brand.
        $this->write(['product_variant_id' => $variant->id], 'color', 'black');
        $this->write(['product_id' => $module->id], 'brand', 'Kingston Technology');
        // While the column is empty, the characteristic is the only word about it and stays allowed.
        $plain = $this->product(null, null);
        $this->write(['product_id' => $plain->id], 'color', 'Green');
        $this->write(['product_id' => $plain->id], 'brand', 'Samsung');
        $this->assertSame(['color', 'brand'], $this->keys($module));
        $this->assertSame(['color', 'brand'], $this->keys($plain));

        // An older card's row is not refused for what it already says: the translator still writes its languages,
        // and a list of corrections removes it.
        $older = $this->olderRow($module, 'condition', 'New');
        $older->update(['translations' => ['cs' => 'Nový', 'uk' => 'Новий']]);
        $this->assertSame('Nový', $older->fresh()->translations['cs']);
        $older->delete();
        $this->assertSame(['color', 'brand'], $this->keys($module));
    }

    public function test_an_approved_card_leaves_out_the_condition_and_a_colour_or_a_brand_that_says_otherwise(): void
    {
        $workflow = app(ProductDraftWorkflow::class);

        $product = $workflow->approve($this->draft('Kingston', 'Black', [
            ['key' => 'condition', 'name' => 'Condition', 'value' => 'New'],
            ['key' => 'color', 'name' => 'Colour', 'value' => 'Green PCB'],
            ['key' => 'brand', 'name' => 'Brand', 'value' => 'Samsung'],
            ['key' => 'cpu', 'name' => 'Processor', 'value' => 'Intel Core i5'],
        ]));

        // The card is approved with its columns; what contradicts them stays out, each with its reason.
        $this->assertSame(['cpu'], $this->keys($product));
        $this->assertSame(['Kingston', 'Black', 'new'], [$product->brand->name, $product->variants()->sole()->color, $product->variants()->sole()->condition]);
        $this->assertSame([
            'condition' => $this->conditionRefusal(),
            'color' => __('Цвет «:value» спорит с цветом конфигурации «:column»: цвет хранит сама конфигурация.', ['value' => 'Green PCB', 'column' => 'Black']),
            'brand' => __('Бренд «:value» спорит с брендом товара «:column»: бренд хранит сам товар.', ['value' => 'Samsung', 'column' => 'Kingston']),
        ], $workflow->refused());

        // A card whose colour and brand agree with its columns keeps them as characteristics: another letter case of
        // the colour, another spelling the brand was given.
        $product->brand->update(['aliases' => ['Kingston Technology']]);
        $agreeing = $workflow->approve($this->draft('Kingston', 'Black', [
            ['key' => 'color', 'name' => 'Colour', 'value' => 'black'],
            ['key' => 'brand', 'name' => 'Brand', 'value' => 'Kingston Technology'],
        ], 'FURY Beast 16'));
        $this->assertSame([], $workflow->refused());
        $this->assertEqualsCanonicalizing(['color', 'brand'], $this->keys($agreeing));
    }

    public function test_the_chat_is_told_why_and_writes_nothing(): void
    {
        $module = $this->product(Brand::query()->create(['name' => 'Kingston', 'slug' => 'kingston']), 'Black');
        $update = $this->update('Добавь в #'.$module->id.': состояние New, цвет Green, бренд Samsung, тип памяти DDR4');

        $result = json_decode((new AddProductSpecifications($update))->handle(new ToolRequest(['product_id' => $module->id,
            'wanted' => 'характеристики', 'facts_json' => json_encode([
                ['name' => 'Condition', 'key' => 'condition', 'value' => 'New', 'from_operator' => true],
                ['name' => 'Colour', 'key' => 'color', 'value' => 'Green', 'from_operator' => true],
                ['name' => 'Brand', 'key' => 'brand', 'value' => 'Samsung', 'from_operator' => true],
                ['name' => 'Memory type', 'key' => 'memory_type', 'value' => 'DDR4', 'from_operator' => true],
            ])])), true);

        $this->assertSame(['Memory type'], array_column($result['added'], 'name'));
        $this->assertSame([
            ['name' => 'Condition', 'value' => 'New', 'reason' => $this->conditionRefusal()],
            ['name' => 'Colour', 'value' => 'Green', 'reason' => __('Цвет «:value» спорит с цветом конфигурации «:column»: цвет хранит сама конфигурация.', ['value' => 'Green', 'column' => 'Black'])],
            ['name' => 'Brand', 'value' => 'Samsung', 'reason' => __('Бренд «:value» спорит с брендом товара «:column»: бренд хранит сам товар.', ['value' => 'Samsung', 'column' => 'Kingston'])],
        ], $result['rejected']);
        $this->assertSame(['memory_type'], $this->keys($module));

        // The chat's own table tool reaches the same refusal in the model, in the same words.
        $service = app(DatabaseOperatorService::class);
        try {
            $service->execute($service->prepare([['action' => 'create', 'table' => 'attribute_values', 'values' => [
                'attribute_definition_id' => $this->definition('condition')->id, 'product_id' => $module->id, 'value' => 'New']]], $update), $update);
            $this->fail('The condition was written as a characteristic.');
        } catch (RuntimeException $exception) {
            $this->assertSame($this->conditionRefusal(), $exception->getMessage());
        }
        $this->assertSame(['memory_type'], $this->keys($module));
    }

    public function test_pasted_rows_and_the_forms_proposals_leave_the_condition_out(): void
    {
        $pasted = app(PastedProductAttributes::class)->merge("Condition\tNew\nMemory type\tDDR4", [], createMissing: true);

        $this->assertSame([1, 1], [$pasted['added'], $pasted['skipped']]);
        $this->assertSame([$this->definition('memory_type')->id], array_map(intval(...), array_column($pasted['rows'], 'attribute_definition_id')));

        // An older card still carries the condition: the form's advisor is never offered it.
        $module = $this->product(null, 'Black');
        $this->olderRow($module, 'condition', 'New');
        $module->attributes()->create(['attribute_definition_id' => $this->definition('rank')->id, 'value' => '2Rx8']);
        $asked = [];
        FormAdvisorAgent::fake(function (string $prompt) use (&$asked): array {
            $asked[] = array_column(json_decode($prompt, true)['candidates'] ?? [], 'key');

            return ['proposals' => []];
        })->preventStrayPrompts();

        app(FormProposals::class)->propose($module);

        $this->assertSame([['rank']], $asked);

        // A question asked before the decision is answered as stale, and the form stays without the condition.
        $ram = Category::query()->where('slug', 'ram')->sole();
        $question = CharacteristicQuestion::query()->create(['kind' => CharacteristicQuestion::FORM, 'status' => 'open', 'payload' => [
            'category_id' => $ram->id, 'category' => $ram->name, 'definition_id' => $this->definition('condition')->id, 'key' => 'condition',
            'name' => 'Состояние', 'value' => 'New', 'product_id' => $module->id, 'held' => true, 'unit' => null, 'variant_id' => null,
            'reason' => 'Asked before the decision.', 'section' => 'main']]);

        $this->assertSame('✖️ «Состояние»: '.$this->conditionRefusal(), app(FormProposals::class)->answer($question, true));
        $this->assertSame('stale', $question->fresh()->status);
        $this->assertNotContains('condition', $this->formKeys($ram));
        $this->assertSame(['condition', 'rank'], $this->keys($module));
    }

    public function test_the_admin_forms_do_not_offer_the_condition_and_say_under_a_colour_that_contradicts_the_configuration(): void
    {
        $this->admin();
        $module = $this->product(null, 'Black');
        $colour = $this->definition('color');
        // An older card still holds the condition as a characteristic until a list removes it.
        $older = $this->olderRow($module, 'condition', 'New');

        $page = Livewire::test(EditProduct::class, ['record' => $module->id]);
        $page->callAction(TestAction::make('add')->schemaComponent('attributes'));
        $row = array_key_last($page->get('data.attributes'));
        $offered = $this->offered($page, "attributes.$row.attribute_definition_id");
        $this->assertNotContains($this->definition('condition')->id, $offered);
        $this->assertContains($colour->id, $offered);

        $page->set("data.attributes.$row.attribute_definition_id", $colour->id)->set("data.attributes.$row.value", 'Green')
            ->call('save')->assertHasFormErrors(["attributes.$row.value"]);
        $this->assertSame([__('Цвет «:value» спорит с цветом конфигурации «:column»: цвет хранит сама конфигурация.', ['value' => 'Green', 'column' => 'Black'])],
            $page->errors()->get("data.attributes.$row.value"));
        $this->assertSame(['condition'], $this->keys($module));

        // The product's table is written before the configurations: a colour they get in the same save is said, and
        // nothing is written halfway.
        $variant = array_key_first($page->get('data.variants'));
        $page->set("data.variants.$variant.color", 'Green')->call('save')->assertHasFormErrors(["attributes.$row.value"]);
        $this->assertSame([__('Сначала сохраните новый цвет конфигурации, потом впишите «:value» в характеристики товара: они записываются раньше конфигураций.', ['value' => 'Green'])],
            $page->errors()->get("data.attributes.$row.value"));
        $this->assertSame(['Black', ['condition']], [$module->variants()->sole()->color, $this->keys($module)]);

        // Saved first, the configuration's colour is the column, and a value that repeats it stands. The older row,
        // left as it was, does not stop the product from being saved.
        $page = Livewire::test(EditProduct::class, ['record' => $module->id]);
        $page->set('data.variants.'.array_key_first($page->get('data.variants')).'.color', 'Green')->call('save')->assertHasNoFormErrors();
        $page->callAction(TestAction::make('add')->schemaComponent('attributes'));
        $row = array_key_last($page->get('data.attributes'));
        $page->set("data.attributes.$row.attribute_definition_id", $colour->id)->set("data.attributes.$row.value", 'green')
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(['Green', ['condition', 'color']], [$module->variants()->sole()->color, $this->keys($module)]);
        $this->assertSame('New', $older->fresh()->value);

        // The category's form offers no condition either: it is a field of each offer.
        $ram = Category::query()->where('slug', 'ram')->sole();
        $form = Livewire::test(EditCategory::class, ['record' => $ram->id]);
        $form->callAction(TestAction::make('add')->schemaComponent('standard_form'));
        $formRow = array_key_last($form->get('data.standard_form'));
        $this->assertNotContains($this->definition('condition')->id, $this->offered($form, "standard_form.$formRow.attribute_definition_id"));
        $this->assertContains($colour->id, $this->offered($form, "standard_form.$formRow.attribute_definition_id"));
    }

    public function test_writing_a_forms_values_as_its_example_leaves_a_colour_that_would_say_otherwise_as_it_stands(): void
    {
        $ram = Category::query()->where('slug', 'ram')->sole();
        app(CategoryStandard::class)->syncForm($ram, [['attribute_definition_id' => $this->definition('color')->id, 'example' => 'Black / Silver',
            'is_required' => false, 'section' => CategoryStandard::MAIN]]);
        $black = $this->product(null, 'Black');
        $silver = $this->product(null, 'Silver');
        $fixed = $this->olderRow($black, 'color', 'black');
        $kept = $this->olderRow($silver, 'color', 'black');

        $changes = app(CategoryStandard::class)->standardizeValues($ram, true);

        // «Black» would contradict the silver configuration: that older row waits for a person, the rest is written.
        $this->assertSame([[$black->id, 'black', 'Black']], array_map(fn (array $change): array => [$change['product'], $change['from'], $change['to']], $changes));
        $this->assertSame(['Black', 'black'], [$fixed->fresh()->value, $kept->fresh()->value]);
    }

    public function test_a_merge_or_a_list_of_corrections_puts_no_value_into_the_condition(): void
    {
        $module = $this->product(null, 'Black');
        $state = $this->definition('state');
        $row = $module->attributes()->create(['attribute_definition_id' => $state->id, 'value' => 'Used']);

        try {
            app(AttributeDictionary::class)->merge($state, $this->definition('condition'));
            $this->fail('A merge put a value into the condition.');
        } catch (CharacteristicRepeatsAColumnException $exception) {
            $this->assertSame($this->conditionRefusal(), $exception->getMessage());
        }
        // The merge is one transaction: nothing of it stays.
        $this->assertSame(['state'], $this->keys($module));
        $this->assertNotNull($state->fresh());

        $result = app(CatalogCorrections::class)->run([
            'values' => [
                ['id' => 'add', 'product' => $module->id, 'do' => 'add', 'key' => 'condition', 'to' => 'Used'],
                ['id' => 'move', 'value_id' => $row->id, 'product' => $module->id, 'key' => 'state', 'value' => 'Used', 'do' => 'move', 'into' => 'condition'],
            ],
            'merges' => [['id' => 'merge', 'from_key' => 'state', 'into_key' => 'condition']],
            'form' => [['id' => 'form', 'category' => 'ram', 'key' => 'condition', 'do' => 'add']],
        ], true);

        $this->assertSame([], $result['done']);
        $this->assertSame(['add' => $this->conditionRefusal(), 'move' => $this->conditionRefusal(),
            'merge' => 'значение #'.$row->id.' под «condition» не встало бы: '.$this->conditionRefusal(), 'form' => $this->conditionRefusal()],
            array_column($result['skipped'], 'text', 'line'));
        $this->assertSame(['state'], $this->keys($module));
        $this->assertNotContains('condition', $this->formKeys(Category::query()->where('slug', 'ram')->sole()));
    }

    public function test_items_sold_otherwise_get_a_copy_of_their_configuration_without_the_condition_an_older_card_carries(): void
    {
        $source = $this->product(null, 'Black', 2)->variants()->sole();
        $source->attributes()->create(['attribute_definition_id' => $this->definition('color')->id, 'value' => 'black']);
        $source->attributes()->create(['attribute_definition_id' => $this->definition('rank')->id, 'value' => '2Rx8']);
        $older = $this->olderRow($source, 'condition', 'Used');

        $change = app(Offers::class)->sellAs($source, ['quantity' => 1], 'new', '1200');

        // The copy is the same model with its characteristics; the older row stays with the original until a list
        // removes it, and the item moves.
        $this->assertSame([true, 1], [$change->created, $change->moved]);
        $this->assertSame([['color', 'black'], ['rank', '2Rx8']], AttributeValue::query()->with('definition')
            ->where('product_variant_id', $change->variant->id)->orderBy('id')->get()
            ->map(fn (AttributeValue $value): array => [$value->definition->key, $value->value])->all());
        $this->assertSame($source->id, $older->fresh()->product_variant_id);
    }

    private function conditionRefusal(): string
    {
        return __('Состояние — поле предложения («Новый», «Б/у»…), а не характеристика: у товара их может быть несколько.');
    }

    private function assertRefused(array $owner, string $key, string $value, string $why): void
    {
        try {
            AttributeValue::query()->create([...$owner, 'attribute_definition_id' => $this->definition($key)->id, 'value' => $value]);
            $this->fail('«'.$value.'» was written as '.$key.'.');
        } catch (CharacteristicRepeatsAColumnException $exception) {
            $this->assertSame($why, $exception->getMessage());
        }
    }

    private function write(array $owner, string $key, string $value): void
    {
        AttributeValue::query()->create([...$owner, 'attribute_definition_id' => $this->definition($key)->id, 'value' => $value]);
    }

    /** A value as an older card holds it, written before the model refused it: a plain row, as it stands in the database. */
    private function olderRow(Product|ProductVariant $owner, string $key, string $value): AttributeValue
    {
        $id = DB::table('attribute_values')->insertGetId(['attribute_definition_id' => $this->definition($key)->id,
            $owner instanceof Product ? 'product_id' : 'product_variant_id' => $owner->id,
            'value' => $value, 'normalized_value' => mb_strtolower($value), 'created_at' => now(), 'updated_at' => now()]);

        return AttributeValue::query()->findOrFail($id);
    }

    /** @return list<string> the keys of the product's values, its own and its configurations', in the order written */
    private function keys(Product $product): array
    {
        return AttributeValue::query()->with('definition')
            ->where(fn ($query) => $query->where('product_id', $product->id)->orWhereIn('product_variant_id', $product->variants()->select('id')))
            ->orderBy('id')->get()->map(fn (AttributeValue $value): string => (string) $value->definition?->key)->all();
    }

    /** @return list<string> */
    private function formKeys(Category $category): array
    {
        $keys = AttributeDefinition::query()->pluck('key', 'id');

        return array_map(fn (array $row): string => (string) $keys[$row['attribute_definition_id']], app(CategoryStandard::class)->formRows($category));
    }

    private function definition(string $key): AttributeDefinition
    {
        return AttributeDefinition::query()->firstOrCreate(['key' => $key], ['label' => ucfirst(str_replace('_', ' ', $key)), 'data_type' => 'text']);
    }

    private function product(?Brand $brand, ?string $colour, int $quantity = 1): Product
    {
        $number = ++$this->sequence;
        $product = Product::query()->create(['title' => 'Column fixture '.$number, 'brand_id' => $brand?->id,
            'category_id' => Category::query()->where('slug', 'ram')->value('id'), 'product_type' => 'component', 'status' => 'published',
            'is_active' => true, 'published_at' => now()]);
        $product->variants()->create(['condition' => 'used', 'color' => $colour, 'currency' => 'CZK', 'quantity' => $quantity,
            'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true, 'price' => 1000]);

        return $product;
    }

    private function update(string $text): TelegramUpdate
    {
        return TelegramUpdate::query()->create(['update_id' => 930000 + ++$this->sequence, 'telegram_user_id' => '12345', 'chat_id' => '98765',
            'message_id' => $this->sequence, 'text' => $text, 'payload' => [], 'status' => 'processing']);
    }

    /** @param  list<array{key: string, name: string, value: string}>  $specifications */
    private function draft(string $brand, ?string $colour, array $specifications, string $model = 'FURY Beast 8'): ProductDraft
    {
        $update = $this->update('Column fixture card');
        $run = AiRun::query()->create(['telegram_update_id' => $update->id, 'provider' => 'openai', 'model' => 'test-fixture',
            'status' => 'completed', 'prompt' => 'Column fixture', 'started_at' => now(), 'completed_at' => now()]);
        $source = 'https://source.example/module';
        $draft = ProductDraft::query()->create([
            'telegram_update_id' => $update->id, 'ai_run_id' => $run->id, 'requested_by_telegram_user_id' => '12345',
            'status' => 'pending_review', 'title' => $brand.' '.$model, 'brand' => $brand, 'model' => $model, 'color' => $colour,
            'condition' => 'new', 'description' => 'A fixture laptop.', 'product_type' => 'laptop', 'category' => 'laptops',
            'specifications' => array_map(fn (array $specification): array => [...$specification, 'group' => null, 'source_url' => $source,
                'source_excerpt' => $specification['name'].': '.$specification['value'].'.'], $specifications),
            'sources' => [['title' => 'Fixture source', 'url' => $source]], 'image_urls' => [],
            'confidence' => 0.95, 'primary_source_url' => $source, 'specifications_reconciled_source_url' => $source,
        ]);
        $draft->media()->create(['disk' => 'public', 'path' => 'drafts/'.$draft->id.'/verified.webp',
            'source_url' => $source.'.webp', 'role' => 'primary', 'mime_type' => 'image/webp',
            'width' => 4096, 'height' => 4096, 'file_size' => 1, 'checksum' => hash('sha256', 'column-'.$draft->id),
            'verification_status' => 'verified', 'sort_order' => 0, 'is_primary' => true]);

        return $draft;
    }

    private function admin(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }

    /** @return list<int|string> the characteristics a row's select offers, across its groups */
    private function offered(Testable $page, string $path): array
    {
        $offered = [];
        foreach ($page->instance()->form->getComponentByStatePath($path)->getOptions() as $key => $option) {
            is_array($option) ? $offered += $option : $offered[$key] = $option;
        }

        return array_keys($offered);
    }
}
