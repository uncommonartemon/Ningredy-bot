<?php

namespace Tests\Feature;

use App\Ai\Tools\SearchCatalog;
use App\Filament\Resources\AttributeDefinitions\Pages\EditAttributeDefinition;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Support\ProductTablePreferences;
use App\Models\AiRun;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\ProductVariant;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\AttributeDictionary;
use App\Services\Catalog\CategoryStandard;
use App\Services\Catalog\ProductAttributeFilters;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use App\Services\Products\CatalogLocales;
use App\Services\Telegram\DraftTelegramPresenter;
use App\Services\Telegram\ProductCardPresenter;
use App\Services\Telegram\TelegramClient;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request as ToolRequest;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-17: a number is read as a number. A characteristic of the type `number` kept its value as free text,
 * and research wrote one number in a new way every time: «1,200 TBW» and «1200 TB» were two rows of a filter, the comma was
 * read as a decimal point, and a kit «16 GB (2 × 8 GB)» had no number the assistant's search could find. A value that
 * begins with one number is that number, with its unit and a note the card keeps. The reading itself is tested in
 * MeasureTest, the display of numbers inside a text in LocalNumbersTest, the keeper's part in AttributeValueKeeperTest.
 */
class NumbersReadAsNumbersTest extends TestCase
{
    use RefreshDatabase;

    private const string NBSP = "\u{00A0}";

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // A value written from the chat asks for its translation and the keeper; neither is looked at here.
        Queue::fake();
    }

    public function test_every_spelling_of_one_number_is_one_row_of_the_storefront_filter_in_the_order_of_the_numbers(): void
    {
        $twelve = collect(['1,200 TBW', '1200 TB', '1 200 TB (5-year warranty)', 'Up to 1,200 TBW'])
            ->map(fn (string $value): Product => $this->product('ssd', ['endurance_tbw' => $value]));
        $six = collect(['600 TBW', '600TB'])->map(fn (string $value): Product => $this->product('ssd', ['endurance_tbw' => $value]));
        $this->product('ssd', ['endurance_tbw' => '500 TB']);
        $this->product('ssd', ['endurance_tbw' => 'Not specified']);

        $options = collect($this->facet($this->catalog(['category' => 'ssd']), 'endurance_tbw')['options']);

        // One row per number, named by the number and not by the first card's spelling, counting every card that says it;
        // the order is the numbers' - a thousands comma no longer reads as 1.2 - and the words come after them.
        $this->assertSame([['500 tb', '500 TB', 1], ['600 tb', '600 TB', 2], ['1200 tb', '1,200 TB', 4], ['not specified', 'Not specified', 1]],
            $options->map(fn (array $option): array => [$option['value'], $option['label'], $option['count']])->all());
        $this->assertEquals(['en' => '1,200 TB', 'cs' => '1'.self::NBSP.'200 TB', 'uk' => '1'.self::NBSP.'200 TB', 'ru' => '1'.self::NBSP.'200 TB'], $options[2]['translations']);
        $ticked = $this->catalog(['category' => 'ssd', 'attributes' => ['endurance_tbw' => ['1200 tb']]]);
        $this->assertEqualsCanonicalizing($twelve->pluck('id')->all(), array_column($ticked['products']['data'], 'id'));
        $this->assertNotContains($six[0]->id, array_column($ticked['products']['data'], 'id'));
    }

    public function test_a_count_is_one_row_whoever_names_the_thing_counted_and_ticking_it_finds_every_card(): void
    {
        $eight = [$this->product('cpu', ['core_count' => '8']), $this->product('cpu', ['core_count' => '8 cores']), $this->product('cpu', [])];
        // The thing named by the row's unit and not in the text: the characteristic itself has no unit.
        $this->write($eight[2], 'core_count', '8', 'cores');
        $this->product('cpu', ['core_count' => '6']);

        $options = collect($this->facet($this->catalog(['category' => 'cpu']), 'core_count')['options']);

        $this->assertSame([['6', '6', 1], ['8', '8', 3]], $options->map(fn (array $option): array => [$option['value'], $option['label'], $option['count']])->all());
        $ticked = $this->catalog(['category' => 'cpu', 'attributes' => ['core_count' => ['8']]]);
        $this->assertEqualsCanonicalizing(array_column($eight, 'id'), array_column($ticked['products']['data'], 'id'));
    }

    public function test_the_admin_lists_one_row_per_number_in_its_order_named_in_its_own_language_and_filters_by_it(): void
    {
        $this->admin();
        $twelve = collect(['1,200 TBW', '1200TB'])->map(fn (string $value): Product => $this->product('ssd', ['endurance_tbw' => $value]));
        $six = $this->product('ssd', ['endurance_tbw' => '600 TB']);
        $five = $this->product('ssd', ['endurance_tbw' => '500 TBW']);
        $ssd = (int) Category::query()->where('slug', 'ssd')->value('id');

        foreach (['ru' => '1'.self::NBSP.'200 TB', 'cs' => '1'.self::NBSP.'200 TB', 'uk' => '1'.self::NBSP.'200 TB', 'en' => '1,200 TB'] as $locale => $label) {
            app()->setLocale($locale);
            // 500, 600, 1,200: the numbers' order, where the alphabet put «1,200» first.
            $this->assertSame(['500 tb' => '500 TB', '600 tb' => '600 TB', '1200 tb' => $label],
                (new ProductAttributeFilters)->forCategory($ssd)['endurance_tbw']['options'], $locale);
            $this->assertSame($label, (new ProductAttributeFilters)->optionName('endurance_tbw', '1200 tb'), $locale);
        }
        app()->setLocale('ru');

        Livewire::test(ListProducts::class)
            ->set('tableDeferredFilters.category_id.value', (string) $ssd)
            ->set('tableDeferredFilters.characteristics.endurance_tbw', ['1200 tb'])
            ->call('applyTableFilters')
            ->assertCanSeeTableRecords($twelve->all())->assertCanNotSeeTableRecords([$six, $five])
            ->assertSee('Ресурс записи (TBW): 1'.self::NBSP.'200 TB');
    }

    /** The search inside a filter's field compares letter by letter: a space that does not break is not the one a keyboard types. */
    public function test_the_admins_filter_finds_a_number_as_the_list_shows_it_and_as_a_keyboard_writes_it(): void
    {
        $this->admin();
        $this->product('ssd', ['endurance_tbw' => '1,200 TBW']);
        $this->product('ssd', ['endurance_tbw' => '600 TB']);
        $ssd = (string) Category::query()->where('slug', 'ssd')->value('id');

        $page = Livewire::test(ListProducts::class)->set('tableDeferredFilters.category_id.value', $ssd);
        $field = collect($page->instance()->getTableFiltersForm()->getFlatFields())->sole(fn (Field $field): bool => $field->getName() === 'endurance_tbw');

        // «1 200» by its name, «1200» by its cell.
        $this->assertSame(['600 tb' => '600 TB', '1200 tb' => '1 200 TB'], $field->getOptions());
        $this->assertSame(['label', 'value'], $field->getSearchableOptionFields());
    }

    public function test_an_address_or_a_table_filter_made_before_ticks_the_number_its_old_spelling_stands_for(): void
    {
        $user = $this->admin();
        $twelve = collect(['1,200 TBW', '1200 TB'])->map(fn (string $value): Product => $this->product('ssd', ['endurance_tbw' => $value]));
        $six = $this->product('ssd', ['endurance_tbw' => '600TB']);
        // A link or a bookmark kept from before names a row as it was then: one card's spelling, lowered.
        $requested = ['category' => 'ssd', 'attributes' => ['endurance_tbw' => ['1,200 tbw', '1200 tb']]];

        $page = $this->get('/catalog?'.http_build_query($requested))->assertOk()->viewData('page');

        parse_str((string) parse_url($page['url'], PHP_URL_QUERY), $query);
        $this->assertSame(['1200 tb'], $query['attributes']['endurance_tbw']);
        $this->assertSame(['endurance_tbw' => ['1200 tb']], $page['props']['filters']['attributes']);
        $this->assertEqualsCanonicalizing($twelve->pluck('id')->all(), array_column($page['props']['products']['data'], 'id'));
        $this->assertSame(['600 tb', '1200 tb'], collect($this->facet($page['props'], 'endurance_tbw')['options'])->pluck('value')->all());

        // The admin's list saved before: the old spelling opens the number's row.
        $ssd = (string) Category::query()->where('slug', 'ssd')->value('id');
        $user->forceFill(['product_table_filters' => ['category_id' => ['value' => $ssd], 'characteristics' => ['endurance_tbw' => ['600tb']]]])->save();
        $this->assertSame(['endurance_tbw' => ['600 tb']], ProductTablePreferences::normalize($user->fresh()->product_table_filters)['characteristics']);
        Livewire::test(ListProducts::class)
            ->assertSet('tableFilters.characteristics.endurance_tbw', ['600 tb'])
            ->assertCanSeeTableRecords([$six])->assertCanNotSeeTableRecords($twelve->all());
    }

    public function test_the_assistants_search_by_memory_finds_a_kit(): void
    {
        $kit = $this->product('ram', ['ram' => '16 GB (2 × 8 GB)'], ['title' => 'Memory kit']);
        $glued = $this->product('ram', ['ram' => '16GB DDR5-4800'], ['title' => 'Memory module']);
        $this->product('ram', ['ram' => '8 GB'], ['title' => 'Memory small']);
        $this->product('ram', ['ram' => '2 × 8 GB'], ['title' => 'Memory pair']);

        $found = json_decode((string) (new SearchCatalog)->handle(new ToolRequest(['query' => 'Memory', 'ram_min' => 16, 'ram_max' => 16])), true);

        // «2 × 8 GB» says no one number and is not found as sixteen; the kit is, by the number it begins with.
        $this->assertEqualsCanonicalizing([$kit->id, $glued->id], array_column($found['products'], 'id'));
    }

    public function test_the_chat_writes_a_number_with_its_note_and_refuses_a_value_that_is_no_number(): void
    {
        $product = $this->product('ram', []);
        $variant = $product->variants()->sole();
        $service = app(DatabaseOperatorService::class);
        $chat = fn (array $values) => $service->execute($service->prepare([['action' => 'create', 'table' => 'attribute_values', 'values' => $values]]));

        // No bare number is needed beside the value; one given that says otherwise does not stay.
        $chat(['attribute_definition_id' => $this->definition('ram')->id, 'product_variant_id' => $variant->id, 'value' => '16 GB (2 × 8 GB)', 'numeric_value' => 2]);
        $value = AttributeValue::query()->where('product_variant_id', $variant->id)->sole();
        $this->assertSame(['16 GB (2 × 8 GB)', '16 gb', '16.0000'], [$value->value, $value->normalized_value, $value->numeric_value]);

        try {
            $chat(['attribute_definition_id' => $this->definition('vram')->id, 'product_id' => $product->id, 'value' => 'Shared with system memory']);
            $this->fail('A numeric characteristic took a value that is no number.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('16 GB (2 × 8 GB)', (string) ($exception->errors()['value'][0] ?? ''));
        }
    }

    public function test_a_value_edited_from_a_number_to_words_loses_its_number_and_what_a_writer_passed_beside_it_does_not_stay(): void
    {
        $variant = $this->product('ram', [])->variants()->sole();
        $value = AttributeValue::query()->create(['attribute_definition_id' => $this->definition('ram')->id, 'product_variant_id' => $variant->id,
            'value' => '16 GB', 'normalized_value' => '16 gb ddr5', 'numeric_value' => 99]);
        $state = fn (): array => [$value->fresh()->value, $value->fresh()->normalized_value, $value->fresh()->numeric_value];
        $this->assertSame(['16 GB', '16 gb', '16.0000'], $state());

        $value->update(['value' => 'Shared with system memory']);
        $this->assertSame(['Shared with system memory', 'shared with system memory', null], $state());
        // A terabyte of a characteristic in gigabytes is 1024 of them, and one row with «1024 GB».
        $value->fresh()->update(['value' => '1 TB']);
        $this->assertSame(['1 TB', '1 tb', '1024.0000'], $state());
        $value->fresh()->update(['value' => '1024 GB']);
        $this->assertSame(['1024 GB', '1 tb', '1024.0000'], $state());
    }

    public function test_a_type_changed_from_text_to_number_and_back_reads_the_values_again_and_leaves_their_words(): void
    {
        $this->admin();
        $cache = AttributeDefinition::query()->create(['key' => 'l3_cache', 'label' => 'L3 cache', 'data_type' => 'text', 'is_filterable' => true, 'is_variant' => false]);
        $then = now()->subMonth()->startOfSecond();
        $plain = $this->product('cpu', ['l3_cache' => '36 MB']);
        $noted = $this->product('cpu', ['l3_cache' => '36MB Intel Smart Cache']);
        $words = $this->product('cpu', ['l3_cache' => 'Unknown']);
        $this->stored($noted, 'l3_cache')->update(['translations' => ['cs' => '36MB Intel Smart Cache']]);
        AttributeValue::query()->update(['updated_at' => $then]);
        $state = fn (Product $product): array => [$this->stored($product, 'l3_cache')->value, $this->stored($product, 'l3_cache')->normalized_value,
            $this->stored($product, 'l3_cache')->numeric_value];

        // The admin's form changes the type as it always could; now the values follow it.
        Livewire::test(EditAttributeDefinition::class, ['record' => $cache->id])
            ->fillForm(['data_type' => 'number', 'default_unit' => 'MB'])->call('save')->assertHasNoFormErrors();

        $this->assertSame(['36 MB', '36 mb', '36.0000'], $state($plain));
        $this->assertSame(['36MB Intel Smart Cache', '36 mb', '36.0000'], $state($noted));
        $this->assertSame(['Unknown', 'unknown', null], $state($words));
        // Nobody edited the values: their words, translations and times stay.
        $this->assertSame(['cs' => '36MB Intel Smart Cache'], $this->stored($noted, 'l3_cache')->translations);
        $this->assertSame([$then->toDateTimeString()], AttributeValue::query()->pluck('updated_at')->map(fn ($at): string => (string) $at)->unique()->values()->all());
        // A new unit reads them again too: 36 MB of a characteristic in KB is 36864 of them, and still the row of 36 MB.
        $cache->fresh()->update(['default_unit' => 'KB']);
        $this->assertSame(['36 MB', '36 mb', '36864.0000'], $state($plain));

        // The chat changes it back: each spelling is its own text again.
        $service = app(DatabaseOperatorService::class);
        $change = fn (string $type) => $service->execute($service->prepare([['action' => 'update', 'table' => 'attribute_definitions',
            'selection' => ['ids' => [$cache->id]], 'values' => ['data_type' => $type]]]));
        $change('text');
        $this->assertSame(['36 MB', '36 mb', null], $state($plain));
        $this->assertSame(['36MB Intel Smart Cache', '36mb intel smart cache', null], $state($noted));
        // A yes/no type takes only answers: a value that is none would stay a text nobody can tick.
        try {
            $change('boolean');
            $this->fail('The chat made a characteristic of the yes/no type of values that are no answers.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data_type', $exception->errors());
        }
        $this->assertSame('text', $cache->fresh()->data_type);
        // The admin's form refuses it the same way.
        $slots = AttributeDefinition::query()->create(['key' => 'm2_slots', 'label' => 'M.2 slots', 'data_type' => 'number', 'is_filterable' => true, 'is_variant' => false]);
        $one = $this->product('cpu', ['m2_slots' => '1']);
        $four = $this->product('cpu', ['m2_slots' => '4']);
        $page = fn () => Livewire::test(EditAttributeDefinition::class, ['record' => $slots->id])->fillForm(['data_type' => 'boolean'])->call('save');
        $page()->assertHasFormErrors(['data_type']);
        $this->assertSame(['number', '1', '4'], [$slots->fresh()->data_type, $this->stored($one, 'm2_slots')->value, $this->stored($four, 'm2_slots')->value]);
        // A characteristic whose every value is an answer becomes one, and so does an empty one.
        $this->stored($four, 'm2_slots')->update(['value' => 'Yes, 2 slots']);
        $page()->assertHasNoFormErrors();
        $this->assertSame(['boolean', 'Yes', 'Yes, 2 slots'], [$slots->fresh()->data_type, $this->stored($one, 'm2_slots')->value, $this->stored($four, 'm2_slots')->value]);
    }

    public function test_the_unit_is_never_written_twice(): void
    {
        $standard = app(CategoryStandard::class);
        // Only a bare number gets the unit after it.
        $this->assertSame(['16 GB', '15,6 inch', '1 TB', '16 GB (2 × 8 GB)', '27 in', 'Shared'], [CategoryStandard::written('16', 'GB'),
            CategoryStandard::written('15,6', 'inch'), CategoryStandard::written('1 TB', 'GB'), CategoryStandard::written('16 GB (2 × 8 GB)', 'GB'),
            CategoryStandard::written('27 in', 'inch'), CategoryStandard::written('Shared', 'GB')]);
        // A bare number is written as the catalog writes it; one with a note keeps its words.
        $written = fn (string $key, string $value, ?string $example = null): string => $standard->standardValue($this->definition($key), $value, $example);
        $this->assertSame(['3.4 GHz', '16 GB', '15.6 in', '27 in', '1 TB', '16 GB (2 × 8 GB)', 'up to 4.7 GHz'], [$written('base_frequency', '3.40 GHz'),
            $written('ram', '16гб'), $written('screen_size', '15.6 inches'), $written('screen_size', '27-inch', '27 in inch'), $written('storage', '1024 GB'),
            $written('ram', '16 GB (2 × 8 GB)'), $written('base_frequency', 'up to 4.7 GHz')]);

        $drive = $this->product('ssd', ['endurance_tbw' => '600']);
        // Approval writes a number with its characteristic's unit beside it: «1 TB» of a characteristic in GB.
        $this->write($drive, 'storage', '1 TB', 'GB');
        // The Telegram card, the dictionary and the admin's list read the same rule.
        $caption = app(ProductCardPresenter::class)->caption($drive->fresh());
        $this->assertStringContainsString(': 1 TB', $caption);
        $this->assertStringContainsString(': 600 TB', $caption);
        $this->assertStringNotContainsString('1 TB GB', $caption);
        $this->assertContains('1 TB ×1', app(AttributeDictionary::class)->detail('storage')['values']);
        app()->setLocale('en');
        $this->assertSame('1 TB', (new ProductAttributeFilters)->optionName('storage', '1 tb'));
    }

    public function test_two_characteristics_of_one_product_that_say_one_number_or_one_answer_do_not_differ(): void
    {
        $capacity = AttributeDefinition::query()->create(['key' => 'capacity', 'label' => 'Capacity', 'data_type' => 'number', 'default_unit' => 'GB',
            'is_filterable' => true, 'is_variant' => false]);
        $memory = AttributeDefinition::query()->create(['key' => 'memory_size', 'label' => 'Memory size', 'data_type' => 'text', 'is_filterable' => true, 'is_variant' => false]);
        $same = $this->product('ssd', ['endurance_tbw' => '1,200 TBW']);
        $this->write($same, 'capacity', '1024 GB');
        $this->write($same, 'memory_size', '1 TB');
        $other = $this->product('ssd', []);
        $this->write($other, 'capacity', '512 GB');
        $this->write($other, 'memory_size', '1 TB');

        $answers = $this->product('ram', []);
        $this->write($answers, 'xmp_support', 'Yes, XMP 3.0');
        $this->write($answers, 'memory_profile', 'Yes');

        $compared = app(AttributeDictionary::class)->compare([$capacity->key, $memory->key]);

        // «1024 GB» and «1 TB» are one number; «512 GB» is another.
        $this->assertSame([2, 1], [$compared['products_with_several'], $compared['products_where_they_differ']]);
        // «Yes, XMP 3.0» and «Yes» are one answer.
        $this->assertSame([1, 0], array_values(array_intersect_key(app(AttributeDictionary::class)->compare(['xmp_support', 'memory_profile']),
            ['products_with_several' => true, 'products_where_they_differ' => true])));
    }

    public function test_the_numbers_of_a_cards_text_are_written_as_its_reader_writes_them_on_every_page_that_shows_it(): void
    {
        $laptop = $this->product('laptops', ['base_frequency' => '3.40'], [
            'title' => 'Laptop 15.6" 3.4 GHz', 'description' => 'Reads up to 14,700 MB/s over PCIe 4.0 x4.',
            'translations' => ['cs' => ['title' => 'Notebook 15.6" 3.4 GHz', 'description' => 'Čte až 14,700 MB/s přes PCIe 4.0 x4.'],
                'uk' => ['title' => 'Ноутбук 15.6" 3.4 GHz', 'description' => 'Читає до 14,700 MB/s через PCIe 4.0 x4.']],
        ], ['name' => '2.5 GHz edition']);
        $offer = $laptop->variants()->sole();
        $cs = 'Notebook 15,6" 3,4 GHz';

        // The product's page: the translations come ready; the English source and the editors' stored texts stay.
        $page = $this->get('/products/'.$laptop->slug)->assertOk();
        $product = $page->viewData('page')['props']['product'];
        $this->assertSame('Laptop 15.6" 3.4 GHz', $product['title']);
        $this->assertSame([$cs, 'Čte až 14'.self::NBSP.'700 MB/s přes PCIe 4.0 x4.'], [$product['translations']['cs']['title'], $product['translations']['cs']['description']]);
        $this->assertSame('Ноутбук 15,6" 3,4 GHz', $product['translations']['uk']['title']);
        $this->assertSame('2,5 GHz edition', $product['variants'][0]['translations']['cs']['name']);
        // A bare number has no translation of its own: the page gets one with its unit, so it adds none.
        $frequency = collect($product['attributes'])->firstWhere('key', 'base_frequency');
        $this->assertEquals(['3.40', ['en' => '3.40 GHz', 'cs' => '3,40 GHz', 'uk' => '3,40 GHz', 'ru' => '3,40 GHz']], [$frequency['value'], $frequency['translations']]);
        $this->assertSame('Notebook 15.6" 3.4 GHz', $laptop->fresh()->translations['cs']['title']);
        // Its head, which a link's preview and a search engine read.
        $head = $page->viewData('head');
        $this->assertStringStartsWith($cs.' — ', $head['title']);
        $this->assertStringContainsString('3,40 GHz', $head['description']);
        $this->assertStringContainsString('Čte až 14 700 MB/s', $head['description']);

        // A list.
        $card = collect($this->catalog(['category' => 'laptops'])['products']['data'])->firstWhere('id', $laptop->id);
        $this->assertSame($cs, $card['translations']['cs']['title']);

        // The cart: its lines, what its message and its head name them by.
        $cart = $this->postJson('/cart/items', ['variant_id' => $offer->id])->assertOk()->json('cart');
        $this->assertSame($cs, $cart['lines'][0]['translations']['cs']['title']);
        $this->assertSame('2,5 GHz edition', $cart['lines'][0]['variant']['translations']['cs']['name']);
        $this->assertStringContainsString($cs, $this->get('/cart/'.$cart['code'])->assertOk()->viewData('head')['description']);

        // The Telegram card, shown in the language chosen for it.
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 73]]));
        app(DraftTelegramPresenter::class)->sendReview(app(TelegramClient::class), '98765', $this->draft());
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) $request['text'], '🏷 Ноутбук 15,6"')
            && str_contains((string) $request['text'], 'Частота до 4,7 GHz')
            && str_contains((string) $request['text'], 'Базова частота: 3,40 GHz'));
    }

    /** English is never changed: its visitor's cards fall back to the shop's main language, but a number set for that language is not his. */
    public function test_a_shop_read_in_english_too_shows_an_english_visitor_the_english_numbers(): void
    {
        CatalogLocales::save(['cs', 'uk'], ['cs', 'uk', 'en'], 'cs');
        $laptop = $this->product('laptops', ['base_frequency' => '3.40'], ['title' => 'Laptop 15.6" 3.4 GHz']);
        $head = fn (string $locale): array => $this->withUnencryptedCookie('catalog_locale', $locale)->get('/products/'.$laptop->slug)->assertOk()->viewData('head');

        $this->assertSame([true, true], [str_starts_with($head('en')['title'], 'Laptop 15.6" 3.4 GHz — '), str_contains($head('en')['description'], '3.40 GHz')]);
        $this->assertSame([true, true], [str_starts_with($head('cs')['title'], 'Laptop 15,6" 3,4 GHz — '), str_contains($head('cs')['description'], '3,40 GHz')]);
        // A translated name is read as before: the bot translates into the shop's languages, never into its source.
        $laptop->update(['translations' => ['cs' => ['title' => 'Notebook 15.6"']]]);
        $this->assertStringStartsWith('Notebook 15,6" — ', $head('en')['title']);
    }

    /** The page reads a configuration's own title and description before the product's; an approved card writes both. */
    public function test_a_configurations_own_title_and_description_have_the_readers_numbers_and_one_without_them_hides_nothing(): void
    {
        $texts = ['cs' => ['title' => 'Disk 3.5" 4 TB', 'description' => 'Čte až 14,700 MB/s.']];
        $drive = $this->product('ssd', [], ['title' => 'Drive 3.5" 4 TB', 'description' => 'Reads up to 14,700 MB/s.', 'translations' => $texts], ['translations' => $texts]);
        $drive->variants()->create(['condition' => 'used', 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock', 'is_active' => true, 'price' => 900]);

        $variants = collect($this->get('/products/'.$drive->slug)->assertOk()->viewData('page')['props']['product']['variants'])->keyBy('condition');

        $this->assertSame(['cs' => ['title' => 'Disk 3,5" 4 TB', 'description' => 'Čte až 14'.self::NBSP.'700 MB/s.']], $variants['new']['translations']);
        // An English text with the reader's numbers would stand before the product's translation.
        $this->assertSame([], $variants['used']['translations']);
    }

    public function test_the_migration_reads_the_numbers_written_before_and_down_gives_each_spelling_its_cell_back(): void
    {
        $then = now()->subMonth()->startOfSecond()->toDateTimeString();
        $product = $this->product('ram', []);
        $variant = $product->variants()->sole();
        // Rows as the catalog held them before the rule, written with plain queries: every spelling its own lowered cell, and
        // the number the old readers found, or none.
        $row = fn (string $key, string $value, ?float $number, ?array $translations = null, ?bool $answer = null): int => DB::table('attribute_values')->insertGetId([
            'attribute_definition_id' => $this->definition($key)->id, 'value' => $value,
            ...($this->definition($key)->is_variant ? ['product_variant_id' => $variant->id] : ['product_id' => $product->id]),
            'normalized_value' => $answer === null ? mb_strtolower(trim($value)) : ($answer ? 'yes' : 'no'), 'numeric_value' => $number,
            'boolean_value' => $answer, 'translations' => $translations === null ? null : json_encode($translations, JSON_UNESCAPED_UNICODE),
            'created_at' => $then, 'updated_at' => $then]);
        $thousands = $row('endurance_tbw', '1,200 TBW', 1.2, ['cs' => '1,200 TBW']);
        $kit = $row('ram', '16 GB (2 × 8 GB)', null);
        $zero = $row('base_frequency', '3.40 GHz', null);
        $words = $row('tdp', '65 W processor base power', null);
        $cores = $row('core_count', '14 (6 Performance-cores + 8 Efficient-cores)', 14);
        $terabyte = $row('storage', '1 TB', 1024);
        $shared = $row('vram', 'Shared with system memory', 5);
        $pair = $row('thread_count', '2 × 8', 2);
        $choice = $row('refresh_rate', '240/360', 240);
        $twice = $row('screen_size', '27 in inch', 27);
        $answer = $row('rpm', 'Yes, fluid bearing', null, null, true);
        $text = $row('memory_type', 'DDR5 4800', 4800);
        $written = [];
        DB::listen(function (QueryExecuted $query) use (&$written): void {
            if (str_starts_with(strtolower($query->sql), 'update')) {
                $written[] = (int) end($query->bindings);
            }
        });
        $read = function (int $id): array {
            $row = DB::table('attribute_values')->find($id);

            return [$row->value, $row->normalized_value, $row->numeric_value === null ? null : round((float) $row->numeric_value, 4),
                $row->translations === null ? null : json_decode($row->translations, true)];
        };
        $migration = require database_path('migrations/2026_12_20_100000_read_numbers_as_numbers.php');

        $migration->up();

        $this->assertSame(['1,200 TBW', '1200 tb', 1200.0, ['cs' => '1,200 TBW']], $read($thousands));
        $this->assertSame(['16 GB (2 × 8 GB)', '16 gb', 16.0, null], $read($kit));
        $this->assertSame(['3.40 GHz', '3.4 ghz', 3.4, null], $read($zero));
        $this->assertSame(['65 W processor base power', '65 w', 65.0, null], $read($words));
        $this->assertSame(['14 (6 Performance-cores + 8 Efficient-cores)', '14', 14.0, null], $read($cores));
        $this->assertSame(['1 TB', '1 tb', 1024.0, null], $read($terabyte));
        // What is no one number keeps its text as its cell and has no number, whatever was stored beside it.
        $this->assertSame(['Shared with system memory', 'shared with system memory', null, null], $read($shared));
        $this->assertSame(['2 × 8', '2 × 8', null, null], $read($pair));
        $this->assertSame(['240/360', '240/360', null, null], $read($choice));
        $this->assertSame(['27 in inch', '27 in', 27.0, null], $read($twice));
        // An answer keeps its cell, and a characteristic of another type is not read at all.
        $this->assertSame(['Yes, fluid bearing', 'yes', null, null], $read($answer));
        $this->assertSame(['DDR5 4800', 'ddr5 4800', 4800.0, null], $read($text));
        // The cells and numbers are the ones the values give themselves when they are saved.
        foreach ([$thousands, $kit, $zero, $words, $cores, $terabyte, $shared, $pair, $choice, $twice] as $id) {
            $value = AttributeValue::query()->findOrFail($id);
            $stored = [$value->normalized_value, $value->numeric_value];
            $value->read($value->definition);
            $this->assertSame($stored, [$value->normalized_value, $value->numeric_value === null ? null : number_format((float) $value->numeric_value, 4, '.', '')], $value->value);
        }
        // Only the rows that change are written, and nobody edited them: their time stays.
        $this->assertEqualsCanonicalizing([$thousands, $kit, $zero, $words, $cores, $shared, $pair, $choice, $twice], $written);
        $this->assertSame([$then], DB::table('attribute_values')->distinct()->pluck('updated_at')->all());
        $written = [];
        $migration->up();
        $this->assertSame([], $written);

        $migration->down();

        // Each spelling is its own cell again; the numbers read stay, as nothing tells the old ones apart.
        $this->assertSame(['1,200 TBW', '1,200 tbw', 1200.0], array_slice($read($thousands), 0, 3));
        $this->assertSame(['16 GB (2 × 8 GB)', '16 gb (2 × 8 gb)', 16.0], array_slice($read($kit), 0, 3));
        $this->assertSame(['3.40 GHz', '3.40 ghz', 3.4], array_slice($read($zero), 0, 3));
        $this->assertSame(['Yes, fluid bearing', 'yes', null], array_slice($read($answer), 0, 3));
    }

    private function admin(): User
    {
        config(['services.admin.name' => 'operator']);
        $user = User::factory()->create(['name' => 'operator', 'is_admin' => true]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        app()->setLocale('ru');

        return $user;
    }

    /**
     * A product on sale with one priced offer, with these values: a characteristic of configurations on the offer.
     *
     * @param  array<string, string>  $values  key => value
     */
    private function product(string $category, array $values, array $product = [], array $offer = []): Product
    {
        $number = ++$this->sequence;
        $made = Product::query()->create(['title' => 'Product '.$number, 'category_id' => Category::query()->where('slug', $category)->value('id'),
            'product_type' => $category === 'laptops' ? 'laptop' : 'component', 'status' => 'published', 'is_active' => true,
            'published_at' => now(), ...$product]);
        $made->variants()->create(['condition' => 'new', 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock',
            'is_default' => true, 'is_active' => true, 'price' => 1000 + $number, ...$offer]);
        foreach ($values as $key => $value) {
            $this->write($made, $key, $value);
        }

        return $made;
    }

    private function write(Product $product, string $key, string $value, ?string $unit = null): AttributeValue
    {
        $definition = $this->definition($key);
        // A kind is filtered by its form's characteristics (decision of 2026-12-17): what is written stands in the form.
        $product->category->standardSource('form')?->attributeDefinitions()->syncWithoutDetaching([$definition->id => ['is_default' => true]]);
        /** @var ProductVariant $offer */
        $offer = $product->variants()->firstOrFail();

        return AttributeValue::query()->create(['attribute_definition_id' => $definition->id, 'value' => $value, 'unit' => $unit,
            ...($definition->is_variant ? ['product_variant_id' => $offer->id] : ['product_id' => $product->id])])->fresh();
    }

    private function stored(Product $product, string $key): AttributeValue
    {
        return AttributeValue::query()->where('product_id', $product->id)->where('attribute_definition_id', $this->definition($key)->id)->sole();
    }

    private function definition(string $key): AttributeDefinition
    {
        return AttributeDefinition::query()->firstOrCreate(['key' => $key],
            ['label' => ucfirst(str_replace('_', ' ', $key)), 'data_type' => 'text', 'is_filterable' => true, 'is_variant' => false]);
    }

    private function catalog(array $filters = []): array
    {
        return $this->get('/catalog?'.http_build_query($filters))->assertOk()->viewData('page')['props'];
    }

    /** @return array<string, mixed> */
    private function facet(array $props, string $key): array
    {
        $facet = collect($props['facets']['attributes'])->firstWhere('key', $key);
        $this->assertNotNull($facet, "No filter {$key}");

        return $facet;
    }

    /** A draft whose card the operator reads in Ukrainian, the language of the Telegram card by default. */
    private function draft(): ProductDraft
    {
        $update = TelegramUpdate::create(['update_id' => 910417, 'chat_id' => '98765', 'telegram_user_id' => '12345',
            'text' => 'Laptop', 'payload' => [], 'status' => 'received']);
        $run = AiRun::create(['telegram_update_id' => $update->id, 'provider' => 'local', 'model' => 'fixture', 'status' => 'completed',
            'prompt' => 'Fixture', 'started_at' => now(), 'completed_at' => now()]);

        return ProductDraft::create(['telegram_update_id' => $update->id, 'ai_run_id' => $run->id,
            'requested_by_telegram_user_id' => '12345', 'title' => 'Laptop 15.6"', 'brand' => 'Lenovo', 'model' => 'ThinkPad E14',
            'description' => 'Frequency up to 4.7 GHz.',
            'translations' => ['uk' => ['title' => 'Ноутбук 15.6"', 'description' => 'Частота до 4.7 GHz.',
                'specifications' => [['key' => 'base_frequency', 'name' => 'Базова частота', 'value' => '3.40 GHz']]]],
            'status' => 'pending_review', 'category' => 'laptops', 'product_type' => 'laptop', 'condition' => 'new',
            'specifications' => [['key' => 'base_frequency', 'name' => 'Base frequency', 'value' => '3.40 GHz',
                'source_url' => 'https://shop.example/e14', 'source_excerpt' => 'Base frequency 3.40 GHz']],
            'sources' => [['url' => 'https://shop.example/e14', 'title' => 'E14']], 'image_urls' => [],
            'primary_source_url' => 'https://shop.example/e14', 'specifications_reconciled_source_url' => 'https://shop.example/e14',
            'gallery_status' => 'complete', 'images_staged_at' => now()]);
    }
}
