<?php

namespace Tests\Feature;

use App\Ai\Tools\SearchCatalog;
use App\Models\AttributeDefinition;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\TelegramUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Tools\Request as ToolRequest;
use Tests\TestCase;

class SearchCatalogToolTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_draft_of_the_same_product_is_named_so_a_new_search_does_not_pay_for_it_again(): void
    {
        $origin = TelegramUpdate::query()->create(['update_id' => 99100, 'telegram_user_id' => '12345', 'chat_id' => '98765', 'message_id' => 1, 'text' => 'x', 'payload' => [], 'status' => 'completed']);
        $run = $origin->aiRuns()->create(['provider' => 'local', 'model' => 'fixture', 'status' => 'completed', 'prompt' => 'x', 'started_at' => now(), 'completed_at' => now()]);
        $draft = ProductDraft::query()->create(['telegram_update_id' => $origin->id, 'ai_run_id' => $run->id, 'requested_by_telegram_user_id' => '12345', 'status' => 'pending_review',
            'title' => 'Samsung PM991 512GB', 'model' => 'PM991', 'specifications' => [['key' => 'mpn', 'name' => 'Part number', 'value' => 'MZALQ512HALU-000L1']], 'sources' => [], 'image_urls' => []]);
        $asking = TelegramUpdate::query()->create(['update_id' => 99101, 'telegram_user_id' => '12345', 'chat_id' => '98765', 'message_id' => 2, 'text' => 'y', 'payload' => [], 'status' => 'processing']);
        $stranger = TelegramUpdate::query()->create(['update_id' => 99102, 'telegram_user_id' => '777', 'chat_id' => '555', 'message_id' => 3, 'text' => 'z', 'payload' => [], 'status' => 'processing']);
        $search = fn (?TelegramUpdate $update, string $query): array => json_decode((string) (new SearchCatalog($update))->handle(new ToolRequest(['query' => $query])), true);

        $this->assertSame($draft->id, $search($asking, 'MZALQ512HALU-000L1')['matching_drafts'][0]['id']);
        $this->assertSame($draft->id, $search($asking, 'Samsung PM991')['matching_drafts'][0]['id']);
        $this->assertSame([], $search($asking, 'Kingston KVR32S22S8/16')['matching_drafts']);
        $this->assertSame([], $search($stranger, 'MZALQ512HALU-000L1')['matching_drafts']);
        $this->assertSame([], $search(null, 'MZALQ512HALU-000L1')['matching_drafts']);

        // The same one however its code is typed, and no other one for a word they share.
        $this->assertSame($draft->id, $search($asking, 'PN:MZALQ512HALU 000L1 2231')['matching_drafts'][0]['id']);
        $this->assertSame([], $search($asking, 'Samsung 990 PRO')['matching_drafts']);

        $draft->update(['status' => 'approved']);
        $this->assertSame([], $search($asking, 'MZALQ512HALU-000L1')['matching_drafts']);
    }

    public function test_condition_and_memory_must_match_one_variant(): void
    {
        $product = $this->product('Laptop X', 'laptop', ['ram' => ['32 GB', 32]]);
        $variant = $product->variants()->create(['quantity' => 1, 'condition' => 'open_box', 'sku' => 'OPEN-123',
            'currency' => 'CZK', 'stock_status' => 'in_stock', 'is_active' => true, 'is_default' => false]);
        $variant->attributes()->create(['attribute_definition_id' => AttributeDefinition::where('key', 'ram')->value('id'), 'value' => '8 GB', 'numeric_value' => 8]);
        $result = json_decode((string) (new SearchCatalog)->handle(new ToolRequest(['query' => 'Laptop X', 'condition' => 'open_box', 'ram_min' => 32])), true);
        $this->assertSame(0, $result['count']);
    }

    public function test_requested_condition_returns_that_variant_not_the_default(): void
    {
        $product = $this->product('Laptop X', 'laptop', []);
        $variant = $product->variants()->create(['quantity' => 1, 'condition' => 'open_box', 'sku' => 'OPEN-123', 'price' => 700,
            'currency' => 'CZK', 'stock_status' => 'in_stock', 'is_active' => true, 'is_default' => false]);
        $result = json_decode((string) (new SearchCatalog)->handle(new ToolRequest(['query' => 'Laptop X', 'condition' => 'open_box'])), true);
        $this->assertSame(1, $result['count']);
        $this->assertSame($variant->id, $result['products'][0]['variant_id']);
        $this->assertSame('open_box', $result['products'][0]['condition']);
    }

    public function test_conversational_request_finds_laptop_by_ram(): void
    {
        $matching = $this->product('Laptop with 8 GB', 'laptop', ['ram' => ['8 GB', 8]]);
        $this->product('Laptop with 32 GB', 'laptop', ['ram' => ['32 GB', 32]]);

        $result = json_decode((string) (new SearchCatalog)->handle(new ToolRequest([
            'query' => 'Привет, как дела, сможешь у нас найти ноутбук, у которого 8 GB RAM?',
        ])), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, $result['count']);
        $this->assertSame($matching->id, $result['products'][0]['id']);
        $this->assertSame('8 GB', $result['products'][0]['attributes']['ram']);
    }

    public function test_browse_catalog_button_phrasing_does_not_zero_out_real_results(): void
    {
        // Real production bug (2026-08-06): the "📦 Каталог" button expands
        // to "Покажи последние активные товары локального каталога." -
        // "последние"/"активные"/"локального"/"каталога" (Russian noun/
        // adjective forms the stopword list didn't cover) survived as
        // required AND-ed search terms that no real product could ever
        // match, so browsing the catalog always reported zero results
        // regardless of what was actually published.
        $product = $this->product('Acer Nitro V 16 AI', 'laptop', []);

        $result = json_decode((string) (new SearchCatalog)->handle(new ToolRequest([
            'query' => 'Покажи последние активные товары локального каталога.',
            'active_only' => true,
        ])), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, $result['count']);
        $this->assertSame($product->id, $result['products'][0]['id']);
    }

    public function test_search_finds_component_by_cpu_attribute_and_includes_hidden_products(): void
    {
        $matching = $this->product('Desktop processor', 'component', [
            'cpu' => ['Intel Core i7-14700', null],
        ], active: false);

        $result = json_decode((string) (new SearchCatalog)->handle(new ToolRequest([
            'query' => 'Найди процессор i7 14700',
            'cpu' => 'i7-14700',
        ])), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, $result['count']);
        $this->assertSame($matching->id, $result['products'][0]['id']);
        $this->assertFalse($result['products'][0]['active']);
    }

    public function test_structured_brand_filter_does_not_replace_an_exact_model_with_another_series(): void
    {
        $this->product(
            'MSI Vector 17 HX AI A2XWJG-009FR',
            'laptop',
            [],
            brand: 'MSI',
            model: 'Vector 17 HX AI A2XWJG-009FR',
        );
        $katana = $this->product(
            'MSI Katana 17 HX B14WGK-059US',
            'laptop',
            [],
            brand: 'MSI',
            model: 'Katana 17 HX B14WGK-059US',
        );

        $result = json_decode((string) (new SearchCatalog)->handle(new ToolRequest([
            'query' => 'MSI Katana 17 HX (B14WGK-059US)',
            'product_type' => 'laptop',
            'brand' => 'MSI',
            'limit' => 10,
        ])), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, $result['count']);
        $this->assertSame($katana->id, $result['products'][0]['id']);
    }

    public function test_structured_brand_filter_returns_nothing_when_the_exact_series_is_absent(): void
    {
        $this->product(
            'MSI Vector 17 HX AI A2XWJG-009FR',
            'laptop',
            [],
            brand: 'MSI',
            model: 'Vector 17 HX AI A2XWJG-009FR',
        );

        $result = json_decode((string) (new SearchCatalog)->handle(new ToolRequest([
            'query' => 'MSI Katana 17 HX (B14WGK-059US)',
            'product_type' => 'laptop',
            'brand' => 'MSI',
            'limit' => 10,
        ])), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(0, $result['count']);
        $this->assertSame([], $result['products']);
    }

    public function test_a_model_code_stays_a_required_term_beside_a_brand_filter(): void
    {
        // The identity check lost its backslashes on 2026-08-10: "\d" became a
        // literal "d", so codes without that letter were silently dropped.
        $this->product('ASUS Zenbook 14 OLED', 'laptop', [], brand: 'ASUS', model: 'UX3405MA-PH77');
        $wanted = $this->product('ASUS Zenbook 14 OLED', 'laptop', [], brand: 'ASUS', model: 'UX3405MA-PH99T');

        $result = $this->search(['query' => 'ASUS Zenbook 14 UX3405MA-PH99T', 'brand' => 'ASUS', 'limit' => 10]);

        $this->assertSame([$wanted->id], array_column($result['products'], 'id'));
    }

    public function test_capacities_in_the_request_are_filters_not_required_words(): void
    {
        $product = $this->product('ASUS Zenbook 14 OLED', 'laptop', ['ram' => ['32 GB', 32]], brand: 'ASUS', model: 'UX3405MA');

        $result = $this->search(['query' => 'ASUS Zenbook 14 32GB 1TB', 'brand' => 'ASUS']);

        $this->assertSame([$product->id], array_column($result['products'], 'id'));
    }

    public function test_an_exact_code_lists_its_product_first_even_when_the_words_miss_it(): void
    {
        // Live #567: the same card was researched again under its other code.
        $gpu = $this->product('ASUS Dual GeForce RTX 4060 OC Edition 8GB GDDR6', 'component', [], brand: 'ASUS', model: 'DUAL-RTX4060-O8G');
        $gpu->variants()->first()->update(['mpn' => '90YV0JC0-M0NA00']);
        $mac = $this->product('Apple MacBook Pro 14-inch M3 Pro', 'laptop', [], brand: 'Apple', model: 'MacBook Pro 14-inch (M3 Pro, 2023)');
        $mac->variants()->first()->update(['mpn' => 'MRX33CZ/A', 'gtin' => '195949076534']);
        $this->product('Other laptop', 'laptop', []);

        $byPart = $this->search(['query' => 'найди 90YV0JC0-M0NA00']);
        $byModel = $this->search(['query' => 'ASUS Dual RTX 4060 (DUAL-RTX4060-O8G) белая', 'brand' => 'ASUS', 'color' => 'white']);
        $byPaddedEan = $this->search(['query' => '0195949076534']);
        $byFamily = $this->search(['query' => 'MRX33']);

        $this->assertSame([$gpu->id, true, '90YV0JC0-M0NA00'], [$byPart['products'][0]['id'], $byPart['products'][0]['exact_code_match'], $byPart['products'][0]['matched_code']]);
        $this->assertSame($gpu->id, $byModel['products'][0]['id']);
        $this->assertTrue($byModel['products'][0]['exact_code_match']);
        $this->assertSame([$mac->id, true], [$byPaddedEan['products'][0]['id'], $byPaddedEan['products'][0]['exact_code_match']]);
        $this->assertArrayNotHasKey('exact_code_match', $byFamily['products'][0] ?? []);
    }

    /** An item the catalog has must not be searched on the internet and written a second time for the way its sticker is typed. */
    public function test_a_code_is_found_however_the_sticker_parts_it(): void
    {
        $module = $this->product('SK hynix 16GB DDR5-5600 SO-DIMM', 'component', [], brand: 'SK hynix', model: 'HMCG78AGBSA095N');
        $module->variants()->first()->update(['mpn' => 'HMCG78AGBSA095N BA', 'gtin' => '814914025932']);
        $this->product('SK hynix 16GB DDR4-3200', 'component', [], brand: 'SK hynix', model: 'HMAG78EXNRA084N');

        foreach (['HMCG78AGBSA095N BA', '16GB 1Rx8 PC5-5600B-SA0-1010-XT HMCG78AGBSA095N BA AD 2341', 'PN:hmcg78agbsa095nba', '0814914025932', '8 14914 02593 2'] as $query) {
            $found = $this->search(['query' => $query, 'product_type' => 'component'])['products'];
            $this->assertSame([$module->id, true], [$found[0]['id'] ?? null, $found[0]['exact_code_match'] ?? null], $query);
        }
    }

    /** A processor has no characteristic «processor»: asked for by that filter it was never there. */
    public function test_a_processor_and_a_card_are_found_by_the_filter_that_names_them(): void
    {
        $processor = $this->product('AMD Ryzen 7 5800X Desktop Processor', 'component', [], brand: 'AMD', model: 'Ryzen 7 5800X');
        $card = $this->product('GIGABYTE GeForce RTX 5070 Ti WINDFORCE OC 16G', 'component', [], brand: 'GIGABYTE', kind: 'gpu');
        $laptop = $this->product('Lenovo LOQ 15', 'laptop', ['cpu' => ['AMD Ryzen 7 250', null], 'gpu' => ['NVIDIA GeForce RTX 5070 Ti', null]], brand: 'Lenovo');

        $this->assertSame([$processor->id], $this->ids(['query' => 'Ryzen 7 5800X', 'cpu' => 'Ryzen 7 5800X', 'brand' => 'AMD', 'product_type' => 'component']));
        $this->assertSame([$card->id], $this->ids(['query' => 'RTX 5070 Ti', 'gpu' => 'RTX 5070 Ti', 'product_type' => 'component']));
        $this->assertSame([$laptop->id], $this->ids(['query' => 'ноутбук', 'gpu' => 'rtx5070ti']));
        // The filters stand apart: «5070» and «GIGABYTE» after it are no size.
        $this->assertSame([$card->id], $this->ids(['query' => 'видеокарта RTX 5070', 'brand' => 'GIGABYTE']));
        $this->assertSame([], $this->ids(['query' => 'RTX 5070', 'brand' => 'MSI']));
    }

    /** Most characteristics belong to the product, whatever configuration is sold. */
    public function test_a_characteristic_of_the_product_answers_for_its_configurations(): void
    {
        $product = $this->product('Lenovo ThinkPad T14', 'laptop', [], brand: 'Lenovo');
        foreach (['ram' => ['16 GB', 16], 'cpu' => ['Intel Core i5-1245U', null]] as $key => [$value, $number]) {
            $product->attributes()->create(['attribute_definition_id' => AttributeDefinition::where('key', $key)->value('id'), 'value' => $value, 'numeric_value' => $number]);
        }
        $larger = $product->variants()->create(['quantity' => 1, 'condition' => 'used', 'sku' => 'T14-32', 'price' => 9000, 'currency' => 'CZK', 'stock_status' => 'in_stock', 'is_active' => true, 'is_default' => false]);
        $larger->attributes()->create(['attribute_definition_id' => AttributeDefinition::where('key', 'ram')->value('id'), 'value' => '32 GB', 'numeric_value' => 32]);

        $sixteen = $this->search(['query' => 'thinkpad i5-1245u', 'ram_min' => 16, 'ram_max' => 16])['products'];
        $this->assertSame([[$product->id, 'new']], array_map(fn (array $row): array => [$row['id'], $row['condition']], $sixteen));
        // The value a word of the query names is shown, though the configuration has none of its own.
        $this->assertSame('Intel Core i5-1245U', $sixteen[0]['attributes']['cpu']);
        // Its own value stands before the product's.
        $this->assertSame([$larger->id], array_column($this->search(['query' => 'thinkpad', 'ram_min' => 32])['products'], 'variant_id'));
        $this->assertSame([], $this->ids(['query' => 'thinkpad', 'ram_min' => 64]));
    }

    /** A model is made in several sizes: a card of another size is not what was asked, and the answer says so. */
    public function test_a_size_the_card_does_not_have_is_told(): void
    {
        $one = $this->product('Samsung 9100 PRO 1TB NVMe SSD', 'component', [], brand: 'Samsung', model: '9100 PRO');
        $two = $this->product('Samsung 9100 PRO 2TB NVMe SSD', 'component', [], brand: 'Samsung', model: '9100 PRO');
        $this->product('Samsung 870 EVO 1TB SSD', 'component', [], brand: 'Samsung', model: '870 EVO');

        $this->assertSame($two->id, $this->search(['query' => 'Samsung 9100 PRO 2 тб'])['products'][0]['id']);
        $four = $this->search(['query' => 'Samsung 9100 PRO 4TB'])['products'];
        $this->assertEqualsCanonicalizing([$one->id, $two->id], array_column($four, 'id'));
        foreach ($four as $row) {
            $this->assertSame(['4TB'], $row['words_not_found']);
            $this->assertTrue($row['model_match']);
            $this->assertArrayNotHasKey('exact_code_match', $row);
        }
    }

    /** A model of one word is a code to who types it, but it is made in several sizes too. */
    public function test_a_model_of_one_word_is_another_item_in_another_size(): void
    {
        $drive = $this->product('Samsung BM9C1a 512GB M.2 2230 NVMe SSD', 'component', [], brand: 'Samsung', model: 'BM9C1a');
        $drive->variants()->first()->update(['mpn' => 'MZAL8512HDLU-00BL1']);
        $flags = fn (string $query): array => array_intersect_key($this->search(['query' => $query])['products'][0],
            array_flip(['id', 'exact_code_match', 'model_match', 'words_not_found']));

        $this->assertSame(['exact_code_match' => true, 'id' => $drive->id], $flags('Samsung BM9C1a 512 ГБ'));
        $this->assertSame(['model_match' => true, 'words_not_found' => ['1TB'], 'id' => $drive->id], $flags('Samsung BM9C1a 1TB'));
        // The code of the item settles it, whatever else the sticker says.
        $this->assertSame(['exact_code_match' => true, 'id' => $drive->id], $flags('Samsung BM9C1a MZAL8512HDLU-00BL1 FW 2B7QGXA7 2024.03'));
    }

    public function test_when_nothing_fits_the_nearest_cards_say_what_they_lack(): void
    {
        $processor = $this->product('AMD Ryzen 7 9800X3D Desktop Processor', 'component', [], brand: 'AMD', model: '100-000001084');
        $card = $this->product('Quadro R732 workstation card', 'component', [], brand: 'AMD');
        foreach (['A' => 'LOQ 15', 'B' => 'Legion 5', 'C' => 'Yoga 7', 'D' => 'IdeaPad 3'] as $code => $name) {
            $this->product('Lenovo '.$name, 'laptop', [], brand: 'Lenovo', model: 'LEN-'.$code);
        }

        $answer = $this->search(['query' => 'AMD R7 9800X3D', 'product_type' => 'component', 'brand' => 'AMD']);
        $this->assertSame([0, [[$processor->id, ['R7']]]], [$answer['count'], array_map(fn (array $near): array => [$near['id'], $near['lacks']], $answer['nearest'])]);
        $this->assertNotSame($card->id, $answer['nearest'][0]['id']);
        // A brand is on many cards, and says nothing of the item.
        $this->assertSame([], $this->search(['query' => 'Lenovo Z50-70', 'product_type' => 'laptop', 'brand' => 'Lenovo'])['nearest']);
        // Every word is there, and it is another item all the same: its condition is named.
        $used = $this->search(['query' => 'Ryzen 7 9800X3D', 'condition' => 'used', 'product_type' => 'component']);
        $this->assertSame([0, $processor->id, ['condition'], 'new'], [$used['count'], $used['nearest'][0]['id'], $used['nearest'][0]['lacks'], $used['nearest'][0]['condition']]);
        $this->assertArrayNotHasKey('nearest', $this->search(['query' => '9800X3D']));
    }

    /** A code with one sign misread was no code of the catalog, and a search was paid for an item the shop has. */
    public function test_a_misread_code_names_its_item(): void
    {
        $server = $this->product('Samsung 32GB DDR4-2400 Registered ECC', 'component', [], brand: 'Samsung', model: 'M393A4K40BB1-CRC0Q');
        $kit = $this->product('Kingston FURY Beast 32GB DDR5-6000', 'component', [], brand: 'Kingston', model: 'KF560C36BBE2K2-32');

        $read = $this->search(['query' => '32GB 2Rx4 PC4-2400T-RA1-11-DC0 M393A4K40BB1-CRCQ0 S02PA406523469D9BA 1652'])['products'][0];
        $this->assertSame([$server->id, true, 'M393A4K40BB1-CRC0Q', 'M393A4K40BB1-CRCQ0'], [$read['id'], $read['similar_code_match'], $read['matched_code'], $read['query_code']]);
        $this->assertArrayNotHasKey('exact_code_match', $read);

        // A sign or two away it is a slip or the next size of the line: not listed as the item, but named.
        $next = $this->search(['query' => 'KF560C36BBE2K2-64']);
        $this->assertSame([0, $kit->id, 'KF560C36BBE2K2-32', ['KF560C36BBE2K2-64']],
            [$next['count'], $next['nearest'][0]['id'], $next['nearest'][0]['similar_code'], $next['nearest'][0]['lacks']]);
        $this->assertSame([], $this->search(['query' => 'KF432C16BB1-16'])['nearest']);
    }

    /** «SSD» in the name of a notebook made it a part, and the notebook was not found. */
    public function test_a_part_named_in_the_words_shuts_no_computer_out(): void
    {
        $laptop = $this->product('Lenovo ThinkPad T14, Core i5, 16 GB, 512 GB SSD', 'laptop', [], brand: 'Lenovo');
        $drive = $this->product('Lenovo ThinkSystem 512 GB SSD', 'component', [], brand: 'Lenovo');

        $this->assertSame([$laptop->id], $this->ids(['query' => 'Lenovo ThinkPad T14 i5 16GB 512GB SSD']));
        // Asked for by the part alone, the part comes, and not what it is built into.
        $this->assertSame([$drive->id], $this->ids(['query' => 'SSD 512 GB Lenovo']));
        // A notebook is a notebook: nothing else stands in for it.
        $this->assertSame([], $this->ids(['query' => 'ноутбук ThinkSystem']));
    }

    /** Nothing tells a component from any other goods: a monitor was entered as one and asked for as the other. */
    public function test_a_monitor_is_found_whichever_of_the_two_kinds_it_is_called(): void
    {
        $monitor = $this->product('Lenovo Legion 27QD-10 27-inch Monitor', 'component', [], brand: 'Lenovo');

        foreach (['component', 'other'] as $type) {
            $this->assertSame([$monitor->id], $this->ids(['query' => 'Lenovo Legion 27QD-10', 'brand' => 'Lenovo', 'product_type' => $type]), $type);
        }
        $this->assertSame([], $this->ids(['query' => 'Lenovo Legion 27QD-10', 'product_type' => 'laptop']));
    }

    public function test_the_words_of_a_request_are_not_asked_of_a_card(): void
    {
        $card = $this->product('MSI GeForce RTX 5070 VENTUS', 'component', [], brand: 'MSI', kind: 'gpu');

        foreach (['какие видеокарты RTX 5070 есть в наличии', 'сколько стоит rtx 5070', 'что у нас есть с RTX 5070?', 'RTX 5070 in stock'] as $query) {
            $this->assertSame([$card->id], $this->ids(['query' => $query]), $query);
        }
    }

    /** @return list<int> */
    private function ids(array $input): array
    {
        return array_column($this->search($input)['products'], 'id');
    }

    private function search(array $input): array
    {
        return json_decode((string) (new SearchCatalog)->handle(new ToolRequest($input)), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, array{string, int|float|null}> $attributes */
    private function product(
        string $title,
        string $type,
        array $attributes,
        bool $active = true,
        string $brand = 'Test',
        ?string $model = null,
        ?string $kind = null,
    ): Product {
        $categorySlug = $kind ?? ($type === 'laptop' ? 'laptops' : 'components');
        $category = Category::query()->where('slug', $categorySlug)->firstOrFail();
        $brandRecord = Brand::query()->firstOrCreate(
            ['slug' => strtolower($brand)],
            ['name' => $brand],
        );
        $product = Product::query()->create([
            'category_id' => $category->id,
            'brand_id' => $brandRecord->id,
            'canonical_key' => fake()->unique()->slug(),
            'product_type' => $type,
            'status' => 'published',
            'slug' => fake()->unique()->slug(),
            'title' => $title,
            'model' => $model,
            'is_active' => $active,
            'published_at' => now(),
        ]);
        $variant = $product->variants()->create([
            'quantity' => 1, 'fingerprint' => fake()->unique()->sha1(),
            'condition' => 'new',
            // What the site shows has a price (decision of 2026-12-19): active_only asks for it.
            'price' => 15000,
            'currency' => 'CZK',
            'stock_status' => 'in_stock',
            'is_default' => true,
            'is_active' => true,
        ]);

        foreach ($attributes as $key => [$value, $number]) {
            $definition = AttributeDefinition::query()->where('key', $key)->firstOrFail();
            $variant->attributes()->create([
                'attribute_definition_id' => $definition->id,
                'value' => $value,
                'numeric_value' => $number,
                'unit' => $key === 'ram' ? 'GB' : null,
            ]);
        }

        return $product->refresh();
    }
}
