<?php

namespace Tests\Feature;

use App\Ai\Agents\ProductResearchAgent;
use App\Jobs\StoreProductImages;
use App\Models\AiRun;
use App\Models\AttributeDefinition;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\AttributeDictionary;
use App\Services\Catalog\CatalogMap;
use App\Services\Catalog\CatalogPlacement;
use App\Services\Catalog\CategoryStandard;
use App\Services\Products\ProductDraftWorkflow;
use App\Services\Products\RequiredSpecifications;
use App\Services\Telegram\DraftTelegramPresenter;
use App\Services\Telegram\TelegramClient;
use Database\Seeders\StarterCatalogSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The starter kinds of goods under their shelves (decisions of 2026-11-04 and 2026-12-30), each naming the characteristics
 * its card must carry; what research did not find, the card says instead of staying silent.
 */
class ComponentKindsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_kinds_are_seeded_under_components_with_their_required_characteristics(): void
    {
        $components = Category::query()->where('slug', 'components')->sole();
        $ssd = Category::query()->where('slug', 'ssd')->sole();

        $this->assertSame((int) $components->id, (int) $ssd->parent_id);
        $this->assertSame('component', $ssd->product_type_affinity);
        $this->assertSame('label', $ssd->photo_identity);
        $this->assertSame('playwright_first', $ssd->gallery_search_strategy);
        $this->assertSame(['mpn', 'storage', 'form_factor', 'interface'], $ssd->requiredAttributeDefinitions()->pluck('key')->all());
        $this->assertSame(['cs' => 'SSD disky', 'en' => 'SSD drives', 'uk' => 'SSD-накопичувачі'],
            $ssd->translations()->orderBy('locale')->pluck('name', 'locale')->all());
        $rpm = AttributeDefinition::query()->where('key', 'rpm')->sole();
        $this->assertSame(['number', 'rpm', false], [$rpm->data_type, $rpm->default_unit, $rpm->is_variant]);
        // A used part's wear belongs to the item sold, not to every item of the model.
        $this->assertTrue(AttributeDefinition::query()->where('key', 'health_percent')->sole()->is_variant);

        // Seeding again adds nothing, and a kind the operator tuned keeps its rows.
        $ssd->update(['product_search_hint' => 'моя подсказка']);
        DB::table('attribute_definition_category')->where('category_id', $ssd->id)
            ->where('attribute_definition_id', AttributeDefinition::query()->where('key', 'form_factor')->value('id'))->delete();
        $counts = fn (): array => [Category::query()->count(), AttributeDefinition::query()->count(), DB::table('attribute_definition_category')->count()];
        $before = $counts();

        app(StarterCatalogSeeder::class)->run();

        $this->assertSame($before, $counts());
        $this->assertSame('моя подсказка', $ssd->fresh()->product_search_hint);
        $this->assertSame(['mpn', 'storage', 'interface'], $ssd->requiredAttributeDefinitions()->pluck('key')->all());
    }

    public function test_boards_power_supplies_and_watches_stand_under_their_shelves_with_its_type_and_photo_rules(): void
    {
        $rules = ['icon', 'product_type_affinity', 'gallery_search_strategy', 'photo_identity', 'minimum_verified_images', 'minimum_image_width', 'minimum_image_height'];
        foreach (['motherboards' => ['components', 'Материнские платы', 'Základní desky', 'Материнські плати', 'Motherboards'],
            'psu' => ['components', 'Блоки питания', 'Napájecí zdroje', 'Блоки живлення', 'Power supplies'],
            'smart-watches' => ['other-tech', 'Умные часы и браслеты', 'Chytré hodinky a náramky', 'Розумні годинники та браслети', 'Smart watches and bands'],
        ] as $slug => [$parent, $name, $cs, $uk, $en]) {
            $kind = Category::query()->where('slug', $slug)->sole();
            $shelf = Category::query()->where('slug', $parent)->sole();
            $this->assertSame([$shelf->id, $name], [$kind->parent_id, $kind->name]);
            $this->assertSame($shelf->only($rules), $kind->only($rules), $slug);
            $this->assertSame(['cs' => $cs, 'en' => $en, 'uk' => $uk], $kind->translations()->orderBy('locale')->pluck('name', 'locale')->all());
            $this->assertNotSame('', trim((string) $kind->product_search_hint));
            $this->assertNotSame('', trim((string) $kind->photo_identity_hint));
        }
        $this->assertSame(['ssd', 'hdd', 'ram', 'cpu', 'gpu', 'motherboards', 'psu'],
            Category::query()->where('slug', 'components')->sole()->children()->pluck('slug')->all());
        foreach (['motherboard_chipset', 'memory_slots', 'storage_slots', 'power_supply_output_power', 'power_supply_efficiency_certification',
            'power_supply_cabling_configuration', 'case_size', 'wireless', 'compatible_devices'] as $key) {
            $definition = AttributeDefinition::query()->where('key', $key)->sole();
            $this->assertNotSame('', trim((string) $definition->label));
            $this->assertEqualsCanonicalizing(['cs', 'en', 'uk'], array_keys($definition->translations), $key);
        }
    }

    /** «Desired» fields stand in the form too: a kind that requires nothing has a form of its own, not its shelf's. */
    public function test_the_forms_of_the_new_kinds_reach_research_with_what_is_required_and_what_is_desired(): void
    {
        $instructions = (string) (new ProductResearchAgent)->instructions();
        foreach (['motherboards' => ['mpn' => 'desired', 'socket' => 'required', 'motherboard_chipset' => 'required', 'form_factor' => 'required',
            'memory_type' => 'required', 'memory_slots' => 'desired', 'storage_slots' => 'desired'],
            'psu' => ['mpn' => 'desired', 'power_supply_output_power' => 'required', 'form_factor' => 'required',
                'power_supply_efficiency_certification' => 'desired', 'power_supply_cabling_configuration' => 'desired'],
            'smart-watches' => ['mpn' => 'desired', 'case_size' => 'desired', 'wireless' => 'desired', 'compatible_devices' => 'desired'],
        ] as $slug => $form) {
            $kind = Category::query()->where('slug', $slug)->sole();
            $standard = app(CategoryStandard::class)->forAgents($kind);
            $this->assertSame($kind->name, $standard['category']);
            $this->assertSame($form, array_column($standard['form'], 'importance', 'key'));
            $this->assertStringContainsString("- {$slug}: search hint: {$kind->product_search_hint} | form: mpn (", $instructions);
        }
        $this->assertStringContainsString('power_supply_output_power (Power supply output power; number in W; required)', $instructions);
    }

    /** The type and the unit decide whether a field is a filter of numbers or of phrases, so a new installation gets exactly these. */
    public function test_every_field_of_every_form_exists_with_its_type_and_unit(): void
    {
        $expected = [
            'mpn' => ['text', null], 'storage' => ['number', 'GB'], 'form_factor' => ['text', null], 'interface' => ['text', null],
            'endurance_tbw' => ['number', 'TB'], 'health_percent' => ['number', '%'], 'power_on_hours' => ['number', 'h'],
            'data_written_tb' => ['number', 'TB'], 'rpm' => ['number', 'rpm'], 'ram' => ['number', 'GB'], 'memory_type' => ['text', null],
            'data_rate' => ['number', 'MT/s'], 'module_type' => ['text', null], 'core_count' => ['number', null], 'thread_count' => ['number', null],
            'base_frequency' => ['number', 'GHz'], 'socket' => ['text', null], 'tdp' => ['number', 'W'], 'gpu' => ['text', null], 'vram' => ['number', 'GB'],
            'motherboard_chipset' => ['text', null], 'memory_slots' => ['number', null], 'storage_slots' => ['text', null],
            'power_supply_output_power' => ['number', 'W'], 'power_supply_efficiency_certification' => ['text', null],
            'power_supply_cabling_configuration' => ['text', null], 'case_size' => ['number', 'mm'], 'wireless' => ['text', null], 'compatible_devices' => ['text', null],
        ];
        foreach (StarterCatalogSeeder::KINDS as $slug => $kind) {
            $fields = Category::query()->where('slug', $slug)->sole()->attributeDefinitions()->get()
                ->mapWithKeys(fn (AttributeDefinition $field): array => [$field->key => [$field->data_type, $field->default_unit]])->all();
            $this->assertSame(array_map(fn (string $key): array => $expected[$key], array_combine($kind['attributes'], $kind['attributes'])), $fields, $slug);
        }
    }

    /** A kind is seeded as its shelf stands: beside a shelf without a type it would be the only category of the starter one. */
    public function test_a_new_kind_takes_the_type_of_its_shelf_an_empty_one_included_and_no_product_falls_into_it(): void
    {
        $seeded = function (?string $type): ?string {
            Category::query()->where('slug', 'smart-watches')->delete();
            Category::query()->where('slug', 'other-tech')->update(['product_type_affinity' => $type]);
            app(StarterCatalogSeeder::class)->run();

            return Category::query()->where('slug', 'smart-watches')->sole()->product_type_affinity;
        };

        $this->assertSame('component', $seeded('component'));
        $this->assertNull($seeded(null));
        foreach ([null, 'headphones'] as $named) {
            $this->assertNull(app(CatalogPlacement::class)->place('other', $named)->category);
        }

        // Without a type a category takes a product of any type, by its name or by a move, and changes nothing in it.
        $watches = Category::query()->where('slug', 'smart-watches')->sole();
        $this->assertSame(['smart-watches', 'smart-watches'], [app(CatalogPlacement::class)->place('other', 'smart-watches')->slug(), app(CatalogPlacement::class)->place('component', 'smart-watches')->slug()]);
        $this->assertStringContainsString("- other-tech: Other electronics [any type]\n  - smart-watches: Умные часы и браслеты / Smart watches and bands", app(CatalogMap::class)->forAgents());
        $band = Product::query()->create(['title' => 'Example band', 'category_id' => Category::query()->where('slug', 'components')->value('id'), 'product_type' => 'component']);
        $band->moveToCategory($watches);
        $this->assertSame([$watches->id, 'component'], [$band->fresh()->category_id, $band->fresh()->product_type]);
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        $this->get('/admin/categories')->assertOk();
        $this->get("/admin/categories/{$watches->id}/edit")->assertOk();
        $this->get("/admin/products/{$band->id}/edit")->assertOk();
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function sameProperty(): array
    {
        return [
            'merged into it earlier' => [['label' => 'Радио', 'aliases' => ['wireless']]],
            'named the same' => [['label' => 'Радио', 'translations' => ['en' => 'Wireless']]],
        ];
    }

    /** One property never gets a second characteristic from an update: the form takes the one the shop has. */
    #[DataProvider('sameProperty')]
    public function test_a_characteristic_the_shop_has_under_another_key_stands_in_the_form_and_is_not_created_again(array $own): void
    {
        Category::query()->where('slug', 'smart-watches')->delete();
        AttributeDefinition::query()->where('key', 'wireless')->delete();
        $radio = AttributeDefinition::query()->create(['key' => 'radio', 'data_type' => 'text', ...$own]);

        app(StarterCatalogSeeder::class)->run();

        $this->assertFalse(AttributeDefinition::query()->where('key', 'wireless')->exists());
        $this->assertSame($radio->id, (new AttributeDictionary)->find('wireless')?->id);
        $this->assertSame(['mpn', 'case_size', 'radio', 'compatible_devices'],
            Category::query()->where('slug', 'smart-watches')->sole()->formDefinitions()->pluck('key')->all());
        $counts = fn (): array => [AttributeDefinition::query()->count(), DB::table('attribute_definition_category')->count(), Category::query()->count()];
        $before = $counts();
        app(StarterCatalogSeeder::class)->run();
        $this->assertSame($before, $counts());
    }

    /** A computer case is no watch: a characteristic that only sounds like the key of another is left alone. */
    public function test_a_characteristic_named_like_the_key_of_another_property_is_not_taken_for_it(): void
    {
        Category::query()->where('slug', 'smart-watches')->delete();
        AttributeDefinition::query()->where('key', 'case_size')->delete();
        AttributeDefinition::query()->create(['key' => 'pc_case_format', 'label' => 'Case size', 'data_type' => 'text']);

        app(StarterCatalogSeeder::class)->run();

        $this->assertSame(['mpn', 'case_size', 'wireless', 'compatible_devices'],
            Category::query()->where('slug', 'smart-watches')->sole()->formDefinitions()->pluck('key')->all());
    }

    /** Two configurations of one laptop differ in these seven: a value of theirs belongs to the configuration, not to the product. */
    public function test_the_first_starter_characteristics_are_created_per_configuration(): void
    {
        $keys = ['cpu', 'gpu', 'ram', 'storage', 'display', 'screen_size', 'refresh_rate'];
        AttributeDefinition::query()->whereIn('key', $keys)->delete();

        app(StarterCatalogSeeder::class)->run();

        $this->assertSame(array_fill_keys($keys, true),
            AttributeDefinition::query()->whereIn('key', $keys)->orderBy('sort_order')->get()->pluck('is_variant', 'key')->all());
    }

    /** Required stays required when the shop holds two fields of a form as one, whichever of them came first. */
    public function test_two_fields_the_shop_joined_are_one_field_of_the_form_and_the_stricter_of_them(): void
    {
        Category::query()->whereIn('slug', ['motherboards', 'laptops'])->delete();
        AttributeDefinition::query()->whereIn('key', ['mpn', 'socket', 'cpu', 'gpu'])->delete();
        AttributeDefinition::query()->create(['key' => 'board_code', 'label' => 'Board code', 'data_type' => 'text', 'aliases' => ['mpn', 'socket']]);
        AttributeDefinition::query()->create(['key' => 'chips', 'label' => 'Chips', 'data_type' => 'text', 'aliases' => ['cpu', 'gpu']]);

        app(StarterCatalogSeeder::class)->run();

        $form = Category::query()->where('slug', 'motherboards')->sole()->formDefinitions()->get();
        $this->assertSame(['board_code', 'motherboard_chipset', 'form_factor', 'memory_type', 'memory_slots', 'storage_slots'], $form->pluck('key')->all());
        $this->assertTrue((bool) $form->first()->pivot->is_required);
        // The first starter characteristics follow the same rule, and a new shelf opens with them.
        $this->assertFalse(AttributeDefinition::query()->whereIn('key', ['cpu', 'gpu'])->exists());
        $this->assertEqualsCanonicalizing(['chips', 'display'], Category::query()->where('slug', 'laptops')->sole()->formDefinitions()->pluck('key')->all());
    }

    public function test_a_category_that_already_has_the_address_of_a_kind_is_left_exactly_as_it_is(): void
    {
        Category::query()->whereIn('slug', ['motherboards', 'psu', 'smart-watches'])->get()->each->delete();
        Category::query()->where('slug', 'other-tech')->update(['slug' => 'gadgets']);
        AttributeDefinition::query()->where('key', 'motherboard_chipset')->update(['label' => 'Chipset', 'translations' => null]);
        $own = Category::query()->create(['name' => 'Платы', 'slug' => 'motherboards', 'is_active' => false, 'sort_order' => 90]);
        $shelf = Category::query()->where('slug', 'components')->value('id');
        $board = Product::query()->create(['title' => 'Example board', 'category_id' => $shelf, 'product_type' => 'component']);
        $before = $own->fresh()->getAttributes();

        app(StarterCatalogSeeder::class)->seedComponentKinds();

        $this->assertSame($before, $own->fresh()->getAttributes());
        $this->assertSame([0, 0], [$own->translations()->count(), $own->attributeDefinitions()->count()]);
        $this->assertSame('Chipset', AttributeDefinition::query()->where('key', 'motherboard_chipset')->sole()->label);
        // A missing kind comes back, one whose shelf is not there does not, and no product changes its place.
        $this->assertSame($shelf, Category::query()->where('slug', 'psu')->sole()->parent_id);
        $this->assertFalse(Category::query()->where('slug', 'smart-watches')->exists());
        $this->assertSame($shelf, $board->fresh()->category_id);
    }

    /** An installation without such goods sees nothing new; the first of them on sale brings its kind everywhere at once. */
    public function test_a_kind_without_goods_is_not_shown_to_a_buyer_in_the_menu_on_the_home_page_in_the_catalog_or_in_the_sitemap(): void
    {
        $kinds = ['motherboards', 'psu', 'smart-watches'];
        $onSale = function (string $category, string $type, string $title): void {
            $product = Product::query()->create(['title' => $title, 'category_id' => Category::query()->where('slug', $category)->value('id'),
                'product_type' => $type, 'status' => 'published', 'is_active' => true]);
            $product->variants()->create(['quantity' => 1, 'price' => 900, 'is_default' => true, 'is_active' => true, 'stock_status' => 'in_stock']);
        };
        $shown = function () use ($kinds): array {
            $props = fn (string $address): array => $this->get($address)->assertOk()->viewData('page')['props'];
            $catalog = $props('/catalog');
            preg_match_all('/category=([a-z0-9-]+)/', (string) $this->get('/sitemap.xml')->assertOk()->getContent(), $listed);
            $named = [
                'menu' => array_column($catalog['board']['kinds'], 'slug'),
                'home' => array_column($props('/')['board']['kinds'], 'slug'),
                'catalog' => array_column([...$catalog['facets']['tiles'], ...$props('/catalog?category=components')['facets']['tiles']], 'slug'),
                'sitemap' => $listed[1],
            ];

            return array_map(fn (array $slugs): array => array_values(array_intersect($kinds, $slugs)), $named);
        };
        $onSale('ssd', 'component', 'Example SSD');
        $onSale('gpu', 'component', 'Example card');
        $onSale('other-tech', 'other', 'Example speaker');

        $this->assertSame(['menu' => [], 'home' => [], 'catalog' => [], 'sitemap' => []], $shown());

        $onSale('motherboards', 'component', 'Example board');
        $this->assertSame(array_fill_keys(['menu', 'home', 'catalog', 'sitemap'], ['motherboards']), $shown());
    }

    public function test_the_placement_keeps_the_kind_research_chose_and_puts_the_rest_in_the_parent_saying_the_kind_is_open(): void
    {
        $placement = app(CatalogPlacement::class);

        $this->assertSame(['ssd', false], [$placement->place('component', 'ssd')->slug(), $placement->place('component', 'ssd')->awaitsKind()]);
        // Before: several categories accepted «component», so a draft without a kind had no category at all.
        // Then a resolver put it in the parent silently; now the placement says the kind is still open.
        $this->assertSame(['components', true], [$placement->place('component', null)->slug(), $placement->place('component', null)->awaitsKind()]);
        $this->assertSame('components', $placement->place('component', 'laptops')->slug());
        $this->assertSame('laptops', $placement->place('laptop', 'ssd')->slug());
    }

    public function test_research_reads_each_kind_under_its_parent_and_the_form_keys_by_slug(): void
    {
        $instructions = (string) (new ProductResearchAgent)->instructions();

        // The map shows a kind indented under its parent; the type is written once, on the parent.
        $this->assertStringContainsString("- components: Components [component]\n  - ssd: SSD-накопители / SSD drives\n", $instructions);
        $this->assertStringContainsString("\n  - ram: Оперативная память / Memory modules\n", $instructions);
        $this->assertStringContainsString('form: mpn (Manufacturer part number; text; required), ram (Memory; number in GB; required), memory_type (Memory type; text; required), data_rate (Data rate; number in MT/s; required), module_type (Module type; text; required)', $instructions);
        preg_match('/^- laptops: (?:search hint|form)[^\n]*/mu', $instructions, $laptops);
        $this->assertStringNotContainsString('required', $laptops[0] ?? '');
        $this->assertStringContainsString('a field no page shows is left out, never guessed', $instructions);
    }

    public function test_the_card_names_the_required_characteristics_research_did_not_find(): void
    {
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 71]]));
        $draft = $this->draft('ssd', [
            ['key' => 'mpn', 'name' => 'Manufacturer part number', 'value' => 'HFM512GDJTNG-8310A'],
            ['key' => 'storage', 'name' => 'Storage capacity', 'value' => '512 GB'],
        ]);

        $this->assertSame(['form_factor', 'interface'], array_column(RequiredSpecifications::forDraft($draft), 'key'));
        $this->assertStringStartsWith('❓ Не найдено: ', (string) RequiredSpecifications::cardLine($draft));
        // The card shows the category's form report (decision of 2026-11-13), naming the same missing fields.
        $line = (string) app(CategoryStandard::class)->reportLine($draft);
        $this->assertStringContainsString('❓ Не найдено: ', $line);
        app(DraftTelegramPresenter::class)->sendReview(app(TelegramClient::class), '98765', $draft->fresh());
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) $request['text'], $line));

        $this->assertNull(RequiredSpecifications::cardLine($this->draft('ssd', [
            ['key' => 'mpn', 'name' => 'Manufacturer part number', 'value' => 'HFM512GDJTNG-8310A'],
            ['key' => 'storage', 'name' => 'Storage capacity', 'value' => '512 GB'],
            ['key' => 'form_factor', 'name' => 'Form factor', 'value' => 'M.2 2280'],
            ['key' => 'interface', 'name' => 'Interface', 'value' => 'PCIe 3.0 x4 NVMe'],
        ])));
        $this->assertNull(RequiredSpecifications::cardLine($this->draft('laptops', [
            ['key' => 'cpu', 'name' => 'Processor', 'value' => 'Intel Core i5-1335U'],
        ], 'laptop')));
    }

    public function test_approval_stores_a_value_by_its_definition_type_and_scope(): void
    {
        Storage::fake('public');
        Queue::fake([StoreProductImages::class]);
        $draft = $this->draft('hdd', [
            ['key' => 'mpn', 'name' => 'Manufacturer part number', 'value' => 'ST1000LM035-1RK172'],
            ['key' => 'storage', 'name' => 'Capacity', 'value' => '1 TB'],
            ['key' => 'rpm', 'name' => 'Spindle speed', 'value' => '5400 rpm'],
            ['key' => 'interface', 'name' => 'Interface', 'value' => 'SATA 6 Gb/s'],
            ['key' => 'power_on_hours', 'name' => 'Power-on hours', 'value' => '12345 h'],
        ], withMedia: true);

        $product = app(ProductDraftWorkflow::class)->approve($draft->fresh());

        $this->assertSame('hdd', $product->category->slug);
        $byKey = fn (string $key): callable => fn (Builder $query) => $query->where('key', $key);
        $rpm = $product->attributes()->whereHas('definition', $byKey('rpm'))->sole();
        $this->assertSame([5400.0, 'rpm'], [(float) $rpm->numeric_value, $rpm->unit]);
        $interface = $product->attributes()->whereHas('definition', $byKey('interface'))->sole();
        $this->assertSame(['SATA 6 Gb/s', null], [$interface->value, $interface->numeric_value]);
        $variant = $product->defaultVariant()->sole();
        $hours = $variant->attributes()->whereHas('definition', $byKey('power_on_hours'))->sole();
        $this->assertSame([12345.0, 'h'], [(float) $hours->numeric_value, $hours->unit]);
        $storage = $variant->attributes()->whereHas('definition', $byKey('storage'))->sole();
        $this->assertSame([1024.0, 'GB'], [(float) $storage->numeric_value, $storage->unit]);
    }

    public function test_the_storefront_lists_a_kind_under_its_parent_category(): void
    {
        $brand = Brand::query()->create(['name' => 'SK hynix', 'slug' => 'sk-hynix', 'is_active' => true]);
        $product = Product::query()->create([
            'category_id' => Category::query()->where('slug', 'ssd')->value('id'), 'brand_id' => $brand->id,
            'product_type' => 'component', 'status' => 'published', 'is_active' => true,
            'title' => 'SK hynix BC501 512GB', 'slug' => 'sk-hynix-bc501-512gb', 'canonical_key' => 'sk-hynix-bc501-512gb',
        ]);
        $product->variants()->create(['quantity' => 1, 'sku' => 'BC501-512', 'price' => 900, 'is_default' => true, 'is_active' => true, 'stock_status' => 'in_stock']);

        $page = $this->get('/catalog?category=components')->assertOk()->viewData('page')['props'];

        $this->assertSame(['SK hynix BC501 512GB'], array_column($page['products']['data'], 'title'));
        // The kind's own page shows the way to it from its parent.
        $kind = $this->get('/catalog?category=ssd')->assertOk()->viewData('page')['props'];
        $this->assertSame(['SK hynix BC501 512GB'], array_column($kind['products']['data'], 'title'));
        $this->assertSame(['components', 'ssd'], array_column($kind['facets']['trail'], 'slug'));
        $this->assertSame([], $this->get('/catalog?category=laptops')->assertOk()->viewData('page')['props']['products']['data']);
    }

    /** @param  list<array{key: string, name: string, value: string}>  $specifications */
    private function draft(string $category, array $specifications, string $productType = 'component', bool $withMedia = false): ProductDraft
    {
        $update = TelegramUpdate::query()->create(['update_id' => random_int(2000, 900000), 'chat_id' => '98765', 'telegram_user_id' => '12345',
            'text' => 'SK hynix BC501', 'payload' => [], 'status' => 'completed']);
        $run = AiRun::query()->create(['telegram_update_id' => $update->id, 'provider' => 'local', 'model' => 'fixture', 'status' => 'completed',
            'prompt' => 'Fixture', 'started_at' => now(), 'completed_at' => now()]);
        $draft = ProductDraft::query()->create(['telegram_update_id' => $update->id, 'ai_run_id' => $run->id,
            'requested_by_telegram_user_id' => '12345', 'title' => 'SK hynix BC501 512GB', 'brand' => 'SK hynix', 'model' => 'HFM512GDJTNG-8310A',
            'description' => 'A 512 GB NVMe drive.', 'status' => 'pending_review', 'category' => $category, 'product_type' => $productType,
            'condition' => 'new', 'specifications' => $specifications, 'sources' => [['url' => 'https://shop.example/bc501', 'title' => 'BC501']],
            'image_urls' => [], 'primary_source_url' => 'https://shop.example/bc501',
            'specifications_reconciled_source_url' => 'https://shop.example/bc501', 'gallery_status' => 'complete', 'images_staged_at' => now()]);
        if ($withMedia) {
            $image = imagecreatetruecolor(800, 800);
            ob_start();
            imagewebp($image);
            $bytes = ob_get_clean();
            imagedestroy($image);
            $path = 'drafts/'.$draft->id.'/test.webp';
            Storage::disk('public')->put($path, $bytes);
            $draft->media()->create(['disk' => 'public', 'path' => $path, 'source_url' => 'https://shop.example/test.webp', 'role' => 'primary',
                'mime_type' => 'image/webp', 'width' => 800, 'height' => 800, 'file_size' => strlen($bytes), 'checksum' => hash('sha256', $bytes),
                'verification_status' => 'verified', 'sort_order' => 0, 'is_primary' => true]);
        }

        return $draft;
    }
}
