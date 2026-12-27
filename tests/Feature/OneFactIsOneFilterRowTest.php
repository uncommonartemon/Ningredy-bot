<?php

namespace Tests\Feature;

use App\Ai\Agents\ProductFormAssistantAgent;
use App\Ai\Agents\ProductResearchAgent;
use App\Ai\Agents\ProductSpecificationReconciliationAgent;
use App\Ai\Agents\ProductSpecificationRepairAgent;
use App\Ai\Agents\ProductTextEvidenceAgent;
use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Agents\TelegramDraftEditAgent;
use App\Ai\Agents\TelegramProductUploadAgent;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Support\CharacteristicsFilter;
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
use App\Services\Catalog\CatalogFacetBuilder;
use App\Services\Catalog\CatalogFilterQuery;
use App\Services\Catalog\CatalogMap;
use App\Services\Catalog\CategoryStandard;
use App\Services\Catalog\FilterCell;
use App\Services\Catalog\ProductAttributeFilters;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use App\Services\Products\AiAttributeGroups;
use App\Services\Products\ProductAttributeConvention;
use App\Services\Products\ProductDraftWorkflow;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-27: one fact is one filter row. One speed of memory stood in a filter under every notation research
 * found, so ticking one of them found some of the modules only. A text is its row without the final note in brackets, a
 * number is read in the unit said for its own too, and whoever writes a value is told one way to write it. The reading of
 * numbers is tested in MeasureTest, of notes in TextValueTest, the keeper's part in AttributeValueKeeperTest.
 */
class OneFactIsOneFilterRowTest extends TestCase
{
    use RefreshDatabase;

    /** Values as cards write them, and as nobody should. */
    private const array AWKWARD = [
        '6000 MHz (XMP Profile 1; base 4800 MHz)', '1600 MHz (DDR4-3200)', '3200 MHz', '3200 MT/s (CL16)', '3200 MT/s / 2933 MHz', 'RDIMM (registered DIMM)',
        'Black (matte) (RAL 9005)', '30 dB (measured (1 m))', '30 dB(A)', '5,000 mAh (typical)', '1,550,000', '1,200.5 GB', '60–120 Hz', '10 to 20 W', 'Up to 5600 MT/s',
        'up to 5,600 MT/s (OC)', 'Up to 128 GB (2 × 64 GB)', 'HDMI (x1); DP (x2)', 'HDMI (x1), DP (x2)', '2 × USB-A; 2 × USB-C (10 Gbps)', '2.4, 5, 6 GHz (tri-band)',
        'Yes', 'no (unbuffered)', 'Yes. (XMP)', 'Yes. (XMP) (EXPO)', 'No; none', 'Non-ECC (unbuffered)', 'Yes/No (by model)', '1', '0', '1 (one)', '0 (none)', 'RDIMM ()', '()', '16 GB ()',
        '1024 Gb', '1024 GB', '5 M', '5 m', '100 Gb/s', '16', '16 (2 × 8)', '1,850 KIOPS (4K)', '1850 kiops', '3 pcs', '(unknown)', "\u{00A0}16\u{00A0}GB\u{00A0}(kit)\u{00A0}",
    ];

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_the_forms_of_one_text_are_one_row_of_the_storefront_and_the_admin_and_ticking_it_finds_them_all(): void
    {
        $user = $this->admin();
        $forms = ['3200 MT/s', '3200 MT/s (DDR4-3200; PC4-25600)', '3200 MT/s (DDR4-3200; PC4-3200AA)', '3200 MT/s (DDR4-3200AA; PC4-25600)', '3200 MT/s (PC4-25600)'];
        $modules = collect($forms)->map(fn (string $value): Product => $this->product('ram', ['speed_grade' => $value]));
        $other = $this->product('ram', ['speed_grade' => '3200 MT/s, CL22']);

        $facet = $this->facet($this->catalog(['category' => 'ram']), 'speed_grade');

        // A note after a comma is a part of the value: a row of its own.
        $this->assertEqualsCanonicalizing([['3200 mt/s', '3200 MT/s', 5], ['3200 mt/s, cl22', '3200 MT/s, CL22', 1]],
            collect($facet['options'])->map(fn (array $option): array => [$option['value'], $option['label'], $option['count']])->all());
        // The row and an address kept from before, which names a cell with its note, tick the same row.
        foreach (['3200 mt/s', '3200 mt/s (ddr4-3200; pc4-25600)'] as $ticked) {
            $page = $this->get('/catalog?'.http_build_query(['category' => 'ram', 'attributes' => ['speed_grade' => [$ticked]]]))->assertOk()->viewData('page');
            $this->assertSame(['speed_grade' => ['3200 mt/s']], $page['props']['filters']['attributes']);
            $this->assertEqualsCanonicalizing($modules->pluck('id')->all(), array_column($page['props']['products']['data'], 'id'), $ticked);
        }
        // The card keeps the words.
        $this->assertSame($forms, $modules->map(fn (Product $module): string => $module->attributes()->sole()->value)->all());

        $ram = Category::query()->where('slug', 'ram')->firstOrFail();
        $this->assertEqualsCanonicalizing(['3200 mt/s' => '3200 MT/s', '3200 mt/s, cl22' => '3200 MT/s, CL22'],
            (new ProductAttributeFilters)->forCategory($ram->id)['speed_grade']['options']);
        $user->forceFill(['product_table_filters' => ['category_id' => ['value' => (string) $ram->id],
            'characteristics' => ['speed_grade' => ['3200 mt/s (pc4-25600)']]]])->save();
        $this->assertSame(['speed_grade' => ['3200 mt/s']], ProductTablePreferences::normalize($user->fresh()->product_table_filters)['characteristics']);
        Livewire::test(ListProducts::class)->assertCanSeeTableRecords($modules->all())->assertCanNotSeeTableRecords([$other]);
    }

    public function test_a_translated_row_is_named_without_the_note(): void
    {
        // A filter of one row is not shown: another value stands beside it.
        $this->product('ram', ['buffering' => 'Unbuffered']);
        $noted = $this->product('ram', ['buffering' => 'Registered (buffered)']);
        $noted->attributes()->sole()->update(['translations' => ['cs' => 'Registrovaná (s vyrovnávací pamětí)', 'uk' => 'Реєстрова (буферизована)']]);
        $option = fn (): array => collect($this->facet($this->catalog(['category' => 'ram']), 'buffering')['options'])->firstWhere('value', 'registered');

        $this->assertSame('Registered', $option()['label']);
        $this->assertSame(['Registrovaná', 'Реєстрова'], [$option()['translations']['cs'], $option()['translations']['uk']]);

        // A value without a note says it best, and what it lacks comes from the one with a note.
        $this->product('ram', ['buffering' => 'Registered'])->attributes()->sole()->update(['translations' => ['cs' => 'Registrovaný']]);
        $this->assertSame([2, 'Registrovaný', 'Реєстрова'], [$option()['count'], $option()['translations']['cs'], $option()['translations']['uk']]);
    }

    public function test_a_number_in_the_unit_said_for_its_own_lands_in_the_row_of_the_number_whichever_way_a_card_brought_it(): void
    {
        $products = collect(['3200 MHz', '3200 MHz (PC4-25600)', '3200 MT/s'])->map(fn (string $value): Product => $this->approve([
            ['key' => 'data_rate', 'name' => 'Data rate', 'value' => $value]]));

        $definition = $this->definition('data_rate');
        $this->assertSame(['number', 'MT/s'], [$definition->data_type, $definition->default_unit]);
        $stored = AttributeValue::query()->where('attribute_definition_id', $definition->id)->orderBy('id')->get();
        $this->product('ram', ['data_rate' => '2400 MT/s']);
        // A bare number is written in its own unit, one with a note stays as written.
        $this->assertSame([['3200 MT/s', '3200 mt/s', '3200.0000', 'MT/s'], ['3200 MHz (PC4-25600)', '3200 mt/s', '3200.0000', 'MT/s'], ['3200 MT/s', '3200 mt/s', '3200.0000', 'MT/s']],
            $stored->map(fn (AttributeValue $value): array => [$value->value, $value->normalized_value, $value->numeric_value, $value->unit])->all());
        $options = $this->facet($this->catalog(['category' => 'ram']), 'data_rate')['options'];
        $this->assertSame([['2400 mt/s', '2400 MT/s', 1], ['3200 mt/s', '3200 MT/s', 3]], array_map(fn (array $option): array => [$option['value'], $option['label'], $option['count']], $options));
        $this->assertSame(['3200 MT/s'], array_values(array_unique($options[1]['translations'])));
        // The page ticks the row by either unit.
        $found = $this->catalog(['category' => 'ram', 'attributes' => ['data_rate' => ['3200 mhz']]]);
        $this->assertEqualsCanonicalizing($products->pluck('id')->all(), array_column($found['products']['data'], 'id'));
    }

    public function test_a_new_characteristic_that_begins_with_a_bare_number_and_its_unit_is_a_number_in_that_unit(): void
    {
        $this->approve(array_map(fn (string $key, string $value): array => ['key' => $key, 'name' => ucfirst(str_replace('_', ' ', $key)), 'value' => $value],
            ['psu_wattage', 'cable_length', 'panel_kind', 'psu_note', 'fan_count', 'speed_range', 'speed_list'],
            ['450 W', '1.5 m', '27-inch WOLED', '450 W (80 Plus)', '3', '60–120 Hz', '60 Hz, 120 Hz']));

        $types = AttributeDefinition::query()->whereIn('key', ['psu_wattage', 'cable_length', 'panel_kind', 'psu_note', 'fan_count', 'speed_range', 'speed_list'])
            ->get()->mapWithKeys(fn (AttributeDefinition $definition): array => [$definition->key => $definition->kind()])->all();

        $this->assertEqualsCanonicalizing(['psu_wattage' => 'number in W', 'cable_length' => 'number in m', 'panel_kind' => 'text', 'psu_note' => 'text',
            'fan_count' => 'text', 'speed_range' => 'text', 'speed_list' => 'text'], $types);
        $this->assertSame('450.0000', $this->definition('psu_wattage')->values()->sole()->numeric_value);
    }

    public function test_the_chat_writes_a_number_in_the_unit_said_for_the_characteristics_own(): void
    {
        $service = app(DatabaseOperatorService::class);
        foreach ([['3200 MHz', null, '3200 MT/s'], ['3200 MHz (XMP)', null, '3200 MHz (XMP)'], ['3200', 'MHz', '3200']] as [$value, $unit, $written]) {
            $product = $this->product('ram', []);
            $service->execute($service->prepare([['action' => 'create', 'table' => 'attribute_values', 'values' => [
                'attribute_definition_id' => $this->definition('data_rate')->id, 'product_id' => $product->id, 'value' => $value, 'unit' => $unit]]]));

            $stored = $product->attributes()->sole();
            $this->assertSame([$written, '3200 mt/s', '3200.0000'], [$stored->value, $stored->normalized_value, $stored->numeric_value]);
            $this->assertNotSame('MHz', $stored->unit);
        }
    }

    public function test_a_merge_works_between_a_product_and_its_configurations(): void
    {
        $shared = $this->definition('fans');
        $own = AttributeDefinition::query()->create(['key' => 'fan_total', 'label' => 'Fan total', 'data_type' => 'text', 'is_filterable' => true, 'is_variant' => true]);
        $make = function (?string $onProduct, array $onOffers) use ($shared, $own): Product {
            $product = $this->product('ram', [], [], ['fingerprint' => 'a']);
            $product->variants()->create(['condition' => 'used', 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock', 'is_active' => true, 'price' => 5, 'fingerprint' => 'b']);
            if ($onProduct !== null) {
                AttributeValue::query()->create(['attribute_definition_id' => $shared->id, 'product_id' => $product->id, 'value' => $onProduct]);
            }
            foreach ($product->variants()->orderBy('id')->get() as $index => $offer) {
                if (isset($onOffers[$index])) {
                    AttributeValue::query()->create(['attribute_definition_id' => $own->id, 'product_variant_id' => $offer->id, 'value' => $onOffers[$index]]);
                }
            }

            return $product;
        };
        $says = fn (Product $product, AttributeDefinition $definition): array => [
            AttributeValue::query()->where('attribute_definition_id', $definition->id)->where('product_id', $product->id)->pluck('value')->all(),
            AttributeValue::query()->where('attribute_definition_id', $definition->id)->whereIn('product_variant_id', $product->variants()->select('id'))->orderBy('product_variant_id')->pluck('value')->all()];
        $both = $make('2', ['2', '3']);
        $alike = $make(null, ['2', '2']);
        $apart = $make(null, ['2', '3']);

        // Into the product's characteristic: its value is there for the configurations too, one they all say becomes the product's.
        $result = app(AttributeDictionary::class)->merge($own, $shared);

        $this->assertSame(['fan_total', 'fans', 3, 3], [$result['from'], $result['into'], $result['moved'], $result['dropped']]);
        $this->assertSame([['2'], []], $says($both, $shared));
        $this->assertSame([['2'], []], $says($alike, $shared));
        // Configurations that differ keep each its own: a merge loses no fact.
        $this->assertSame([[], ['2', '3']], $says($apart, $shared));

        // Into the configurations' characteristic: a product's value goes to each configuration without one.
        $own = AttributeDefinition::query()->create(['key' => 'fan_amount', 'label' => 'Fan amount', 'data_type' => 'text', 'is_filterable' => true, 'is_variant' => true]);
        AttributeValue::query()->create(['attribute_definition_id' => $own->id, 'product_variant_id' => $both->variants()->orderBy('id')->value('id'), 'value' => '9']);

        app(AttributeDictionary::class)->merge($shared, $own);

        $this->assertSame([[], ['9', '2']], $says($both, $own));
        $this->assertSame([[], ['2', '2']], $says($alike, $own));
        $this->assertSame([[], ['2', '3']], $says($apart, $own));
        $this->assertSame(0, AttributeValue::query()->whereNotIn('attribute_definition_id', AttributeDefinition::query()->select('id'))->count());
    }

    public function test_a_merge_says_nothing_new_of_a_configuration_and_loses_no_words(): void
    {
        $merged = function (array $onOffers, int $offers): array {
            $number = ++$this->sequence;
            [$own, $shared] = array_map(fn (bool $variant): AttributeDefinition => AttributeDefinition::query()->create(['key' => 'm'.$number.($variant ? '_own' : '_shared'),
                'label' => 'M '.$number.($variant ? ' own' : ' shared'), 'data_type' => 'number', 'default_unit' => 'GB', 'is_variant' => $variant]), [true, false]);
            $product = $this->product('ram', [], [], ['fingerprint' => 'first']);
            for ($index = 1; $index < $offers; $index++) {
                $product->variants()->create(['condition' => 'used', 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock', 'is_active' => true, 'price' => 5, 'fingerprint' => 'n'.$index]);
            }
            foreach ($product->variants()->orderBy('id')->pluck('id') as $index => $id) {
                if (isset($onOffers[$index])) {
                    AttributeValue::query()->create(['attribute_definition_id' => $own->id, 'product_variant_id' => $id, 'value' => $onOffers[$index]]);
                }
            }
            $result = app(AttributeDictionary::class)->merge($own, $shared);
            $values = $shared->values()->orderBy('product_variant_id')->get();

            return [$result['dropped'], $values->whereNotNull('product_id')->pluck('value')->all(), $values->whereNull('product_id')->pluck('value')->values()->all()];
        };

        $this->assertSame([0, [], ['16 GB']], $merged(['16 GB'], 3));
        $this->assertSame([0, [], ['16 GB, 2 × 8 GB', '16 GB, 1 × 16 GB']], $merged(['16 GB, 2 × 8 GB', '16 GB, 1 × 16 GB'], 2));
        $this->assertSame([0, [], ['Yes, 2 slots', 'Yes, 1 slot']], $merged(['Yes, 2 slots', 'Yes, 1 slot'], 2));
        $this->assertSame([1, ['16 GB'], []], $merged(['16 GB', '16 GB'], 2));
    }

    public function test_a_text_row_writes_four_digits_together_for_every_reader(): void
    {
        $this->admin();
        $this->product('ram', ['reach' => 'Up to 7,250 MB/s'])->attributes()->sole()->update(['translations' => ['cs' => 'Až 7,250 MB/s', 'uk' => 'До 7 250 МБ/с']]);
        $this->product('ram', ['reach' => 'Up to 14,700 MB/s']);

        $options = collect($this->facet($this->catalog(['category' => 'ram']), 'reach')['options'])->keyBy('value');
        $row = $options['up to 7250 mb/s'];
        $this->assertSame(['Up to 7250 MB/s', 'Až 7250 MB/s', 'До 7250 МБ/с'], [$row['label'], $row['translations']['cs'], $row['translations']['uk']]);
        $this->assertSame('Up to 14,700 MB/s', $options['up to 14700 mb/s']['label']);
        $ram = Category::query()->where('slug', 'ram')->firstOrFail();
        $this->assertSame(['up to 14700 mb/s' => "Up to 14\u{00A0}700 MB/s", 'up to 7250 mb/s' => 'Up to 7250 MB/s'],
            collect((new ProductAttributeFilters)->forCategory($ram->id)['reach']['options'])->sortKeys()->all());
    }

    public function test_an_amount_written_with_and_without_the_thousands_comma_is_one_row(): void
    {
        $this->admin();
        $phones = collect(['5,000 mAh (typical)', '5000 mAh'])->map(fn (string $value): Product => $this->product('ram', ['charge' => $value]));
        $this->product('ram', ['charge' => '4500 mAh']);

        $rows = fn (): array => array_map(fn (array $option): array => [$option['value'], $option['label'], $option['count']],
            $this->facet($this->catalog(['category' => 'ram']), 'charge')['options']);
        $this->assertEqualsCanonicalizing([['5000 mah', '5000 mAh', 2], ['4500 mah', '4500 mAh', 1]], $rows());
        $ram = Category::query()->where('slug', 'ram')->firstOrFail();
        $this->assertEqualsCanonicalizing(['5000 mah' => '5000 mAh', '4500 mah' => '4500 mAh'], (new ProductAttributeFilters)->forCategory($ram->id)['charge']['options']);
        // An address made with the comma ticks the row.
        $found = $this->catalog(['category' => 'ram', 'attributes' => ['charge' => ['5,000 mah (typical)']]]);
        $this->assertEqualsCanonicalizing($phones->pluck('id')->all(), array_column($found['products']['data'], 'id'));
    }

    public function test_a_value_of_a_number_characteristic_that_is_no_number_is_a_row_that_can_be_ticked(): void
    {
        $this->admin();
        $this->definition('data_rate')->update(['data_type' => 'number', 'default_unit' => 'MT/s']);
        $values = ['6000 MHz (XMP Profile 1; base 4800 MHz)', '1600 MHz (3200 MT/s)', '1600 MHz (DDR4-3200)', '3200 MHz (base 2133 MHz)'];
        $made = [];
        foreach ([...$values, '6000 MT/s', '1600 MT/s', '3200 MT/s'] as $value) {
            $made[$value] = $this->product('ram', ['data_rate' => $value])->id;
        }

        $this->assertEveryRowFindsWhatItCounts('data_rate', count($made));
        foreach ($values as $value) {
            $cell = $this->stored(Product::query()->findOrFail($made[$value]), 'data_rate')->normalized_value;
            $this->assertSame(mb_strtolower($value), $cell);
            // The row is named with the note it is told apart by, and an address in the card's own spelling ticks it too.
            $facet = collect($this->facet($this->catalog(['category' => 'ram']), 'data_rate')['options'])->keyBy('value');
            $this->assertSame($value, $facet[$cell]['label']);
            foreach ([$cell, $value] as $ticked) {
                $found = $this->catalog(['category' => 'ram', 'attributes' => ['data_rate' => [$ticked]]]);
                $this->assertSame([[$made[$value]], [$cell]], [array_column($found['products']['data'], 'id'), $found['filters']['attributes']['data_rate']]);
            }
        }
        $this->assertSame([$made['6000 MT/s']], $this->ticked('data_rate', '6000 mt/s'));
        $this->assertSame([$made['6000 MT/s']], $this->ticked('data_rate', '6000 MHz'));
    }

    public function test_a_value_a_number_or_yes_no_characteristic_does_not_read_keeps_its_whole_text(): void
    {
        foreach (['5,000 mAh (typ.)' => '5000 mah', 'A (b)' => 'a'] as $value => $cut) {
            foreach ([['number', 'GB'], ['boolean', null]] as [$type, $own]) {
                $this->assertSame(mb_strtolower($value), FilterCell::of($value, $type, $own), $type.' '.$own.': '.$value);
                $this->assertSame([$value, null], [FilterCell::bare($value, $type), FilterCell::note($value, $type)]);
            }
            $this->assertSame($cut, FilterCell::of($value, 'text'));
        }
    }

    public function test_the_admin_offers_a_products_value_only_where_a_configuration_inherits_it(): void
    {
        $this->admin();
        $offer = fn (Product $product, string $value): AttributeValue => AttributeValue::query()->create([
            'attribute_definition_id' => $this->definition('panel')->id, 'product_variant_id' => $product->variants()->orderBy('id')->value('id'), 'value' => $value]);
        $rows = function (): array {
            $this->app->forgetScopedInstances();
            $options = app(ProductAttributeFilters::class)->forCategory(Category::query()->where('slug', 'ram')->value('id'))['panel']['options'];

            return collect($options)->keys()->mapWithKeys(fn (string $cell): array => [$cell => Product::query()->whereHas('variants',
                fn ($variants) => app(CatalogFilterQuery::class)->attributes($variants, CharacteristicsFilter::chosen(['panel' => [$cell]])))->orderBy('id')->pluck('id')->all()])->sortKeys()->all();
        };
        $other = $this->product('ram', ['panel' => 'TN']);
        $overridden = $this->product('ram', ['panel' => 'IPS']);
        $offer($overridden, 'OLED');

        // The only configuration says otherwise than its product: the product's own value is nobody's.
        $this->assertSame(['oled' => [$overridden->id], 'tn' => [$other->id]], $rows());

        // One of two configurations says otherwise: the other one has the product's value.
        $both = $this->product('ram', ['panel' => 'VA'], [], ['fingerprint' => 'a']);
        $both->variants()->create(['condition' => 'used', 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock', 'is_active' => true, 'price' => 5, 'fingerprint' => 'b']);
        $offer($both, 'Mini LED');
        $this->assertSame(['mini led' => [$both->id], 'oled' => [$overridden->id], 'tn' => [$other->id], 'va' => [$both->id]], $rows());
        // The storefront offers the same rows.
        $this->assertEqualsCanonicalizing(array_keys($rows()), array_column($this->facet($this->catalog(['category' => 'ram']), 'panel')['options'], 'value'));
    }

    public function test_the_unseen_characters_around_a_value_are_not_stored_and_its_row_can_be_ticked(): void
    {
        $this->product('ram', ['reach' => 'Short', 'data_rate' => '2400 MT/s']);
        foreach (["\u{200B}", "\u{200C}", "\u{200D}", "\u{2060}", "\u{FEFF}"] as $at => $unseen) {
            foreach ([['reach', $unseen.' Long '.$at.$unseen, 'Long '.$at], ['reach', 'Wide '.$at.$unseen.' (a note)', 'Wide '.$at.$unseen.' (a note)'],
                ['data_rate', $unseen.'320'.$at.' MT/s', '320'.$at.' MT/s']] as [$key, $given, $kept]) {
                $product = $this->product('ram', [$key => $given]);
                $stored = $this->stored($product, $key);
                $this->assertSame($kept, $stored->value);
                $this->assertDoesNotMatchRegularExpression('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', $stored->normalized_value);
                $this->assertSame($stored->normalized_value, FilterCell::of($given, $stored->definition->data_type, $stored->definition->default_unit));
                $found = $this->catalog(['category' => 'ram', 'attributes' => [$key => [$stored->normalized_value]]]);
                $this->assertSame([$product->id], array_column($found['products']['data'], 'id'));
            }
        }
    }

    public function test_a_row_as_long_as_the_column_can_be_ticked_by_its_address(): void
    {
        $long = $this->product('ram', ['reach' => rtrim(str_repeat('Long word ', 25))]);
        $this->product('ram', ['reach' => 'Short']);

        $found = $this->catalog(['category' => 'ram', 'attributes' => ['reach' => [$this->stored($long, 'reach')->normalized_value]]]);

        $this->assertSame([$long->id], array_column($found['products']['data'], 'id'));
    }

    public function test_the_cell_of_a_cell_is_the_cell_itself_and_every_row_finds_the_products_it_counted(): void
    {
        $this->admin();
        $values = [...self::AWKWARD, str_repeat('Long word ', 25).'(a note over the end of the column)', 'Yes'.str_repeat(' ', 260).'indeed',
            '5 GB '.str_repeat('and more ', 30).'+ 8 GB'];
        foreach ([['text', null], ['number', null], ['number', 'MT/s'], ['number', 'MHz'], ['number', 'GB'], ['number', 'm'], ['number', 'KIOPS'], ['boolean', null]] as $at => [$type, $own]) {
            $definition = $this->definition('awkward-'.$at);
            $definition->update(['data_type' => $type, 'default_unit' => $own]);
            foreach ($values as $value) {
                $row = $this->write($this->product('ram', []), $definition->key, $value);
                $cell = FilterCell::of($value, $type, $own);
                $says = $type.' '.$own.': '.$value;
                $this->assertSame($cell, $row->normalized_value, $says);
                $this->assertSame($cell, FilterCell::of($cell, $type, $own), $says);
                $this->assertSame($cell, (new ProductAttributeFilters)->cell($definition->key, $cell), $says);
                $this->assertLessThanOrEqual(255, mb_strlen($cell));
                // What is no number and no answer never stands in the row of one.
                if ($row->numeric_value === null && $row->boolean_value === null) {
                    $this->assertNotContains($cell, AttributeValue::query()->where('attribute_definition_id', $definition->id)
                        ->where(fn ($query) => $query->whereNotNull('numeric_value')->orWhereNotNull('boolean_value'))->pluck('normalized_value')->all(), $says);
                }
            }
            // A second product of each value: a filter whose every product has a row of its own is not offered.
            foreach ($values as $value) {
                $this->write($this->product('ram', []), $definition->key, $value);
            }
            $this->assertEveryRowFindsWhatItCounts($definition->key, 2 * count($values));
            Product::query()->get()->each->delete();
        }
    }

    public function test_a_characteristic_of_the_starter_list_is_made_with_the_lists_type_whatever_its_first_value(): void
    {
        AttributeDefinition::query()->whereIn('key', ['data_rate', 'tdp', 'socket', 'ram'])->delete();

        $this->approve(array_map(fn (string $key, string $value): array => ['key' => $key, 'name' => $key, 'value' => $value],
            ['data_rate', 'tdp', 'socket', 'ram'], ['3200 MHz', '65 W (base)', '450 W', '16 GB']));

        $this->assertSame(['number in MT/s', 'number in W', 'text', 'number in GB'],
            array_map(fn (string $key): string => $this->definition($key)->kind(), ['data_rate', 'tdp', 'socket', 'ram']));
        $this->assertSame('3200 MT/s', $this->definition('data_rate')->values()->sole()->value);
    }

    public function test_two_characteristics_that_say_one_number_in_units_said_for_one_another_or_one_text_with_a_note_do_not_differ(): void
    {
        $this->product('ram', ['clock_text' => '3200 MHz (PC4-25600)', 'data_rate' => '3200 MT/s']);
        $dictionary = app(AttributeDictionary::class);
        $this->assertSame(0, $dictionary->conflicts('clock_text', 'data_rate'));
        $this->product('ram', ['clock_text' => '2933 MHz', 'data_rate' => '3200 MT/s']);
        $this->assertSame(1, $dictionary->conflicts('clock_text', 'data_rate'));

        $this->product('ram', ['build' => 'RDIMM (registered DIMM)', 'module_type' => 'RDIMM']);
        $this->assertSame(0, $dictionary->conflicts('build', 'module_type'));
    }

    public function test_every_agent_that_writes_characteristics_reads_one_text_on_how(): void
    {
        $agents = [new ProductResearchAgent, new ProductTextEvidenceAgent, new ProductSpecificationReconciliationAgent('shop.example', 1),
            new ProductSpecificationRepairAgent('shop.example', 1), new TelegramDraftEditAgent, new TelegramProductUploadAgent,
            new ServerAssistantAgent(new TelegramUpdate), new ProductFormAssistantAgent('enrich'), new ProductFormAssistantAgent('chat')];

        foreach ($agents as $agent) {
            $instructions = (string) $agent->instructions();
            $this->assertSame(1, substr_count($instructions, ProductAttributeConvention::VALUES), $agent::class);
            $this->assertDoesNotMatchRegularExpression('/numbers(?:,| and)\s+units\s+as\s+published|numbers\s+and\s+units\s+exactly|value exactly as the operator|units and words unchanged|numbers exactly/',
                (string) preg_replace('/\s+/', ' ', $instructions), $agent::class);
            $this->assertStringNotContainsString('left as the operator gave it', $instructions, $agent::class);
        }
        // The tools that hand a task to one of them say the same, and that the quotation keeps the page's words.
        foreach (['AddProductSpecifications', 'EditProductDraft'] as $tool) {
            $source = (string) file_get_contents(app_path('Ai/Tools/'.$tool.'.php'));
            $this->assertStringContainsString('How the value of a characteristic is written', $source, $tool);
            $this->assertStringNotContainsString('keep numbers and units', $source, $tool);
        }
    }

    public function test_an_agent_is_shown_the_type_and_the_unit_of_every_characteristic(): void
    {
        $form = Category::query()->where('slug', 'ram')->firstOrFail();

        $this->assertStringContainsString('data_rate (Data rate; number in MT/s', app(AttributeDictionary::class)->vocabulary());
        // The assistant writes characteristics itself: it reads the same dictionary.
        $this->assertStringContainsString(app(AttributeDictionary::class)->vocabulary(), (string) (new ServerAssistantAgent(new TelegramUpdate))->instructions());
        $this->assertStringContainsString('data_rate (Data rate; number in MT/s; required)', app(CatalogMap::class)->formsForAgents());
        $this->assertSame('number in MT/s', collect(app(CategoryStandard::class)->forAgents($form)['form'])->firstWhere('key', 'data_rate')['type']);
        $this->assertSame('number', collect(app(AttributeDictionary::class)->entries())->firstWhere('key', 'data_rate')['type']);
        $this->assertStringContainsString('"key":"data_rate","label":"Скорость памяти","type":"number in MT/s"', AiAttributeGroups::instructions());
    }

    public function test_the_migration_reads_the_stored_texts_without_their_notes_and_leaves_answers_and_numbers(): void
    {
        $then = now()->subMonth()->startOfSecond()->toDateTimeString();
        $product = $this->product('ram', []);
        $this->definition('data_rate')->update(['data_type' => 'number', 'default_unit' => 'MT/s']);
        $this->definition('data_rate_unread')->update(['data_type' => 'number', 'default_unit' => 'MT/s']);
        $row = function (string $key, string $value, string $cell, ?float $number = null, ?bool $answer = null) use ($product, $then): int {
            return DB::table('attribute_values')->insertGetId(['attribute_definition_id' => $this->definition($key)->id, 'product_id' => $product->id, 'value' => $value,
                'normalized_value' => $cell, 'numeric_value' => $number, 'boolean_value' => $answer, 'created_at' => $then, 'updated_at' => $then]);
        };
        $long = str_repeat('Long word ', 25).'(a note as long as the column ends in it)';
        $ids = [
            'noted' => $row('t_noted', 'RDIMM (registered DIMM)', 'rdimm (registered dimm)'),
            'cyrillic' => $row('t_cyrillic', 'Чёрный (Матовый) (RAL 9005)', 'чёрный (матовый) (ral 9005)'),
            'long' => $row('t_long', $long, mb_substr(mb_strtolower($long), 0, 255)),
            'plain' => $row('t_plain', 'UDIMM', 'udimm'),
            'comma' => $row('t_comma', 'M.2 2280, single-sided', 'm.2 2280, single-sided'),
            'list' => $row('t_list', 'HDMI (x1); DP (x2)', 'hdmi (x1); dp (x2)'),
            'last part' => $row('t_last_part', '2 × USB-A; 2 × USB-C (10 Gbps)', '2 × usb-a; 2 × usb-c (10 gbps)'),
            'thousands' => $row('t_thousands', '5,000 mAh', '5,000 mah'),
            'noted thousands' => $row('t_noted_thousands', 'Up to 1,550,000 IOPS (4K)', 'up to 1,550,000 iops (4k)'),
            'glued' => $row('t_glued', '30 dB(A)', '30 db(a)'),
            'answer' => $row('t_answer', 'No (non-ECC)', 'no', null, false),
            'number' => $row('data_rate', '3200 MT/s (CL22)', '3200 mt/s', 3200),
            'answer once cut' => $row('t_answer_once_cut', 'Yes. (XMP)', 'yes. (xmp)'),
            'number unread' => $row('data_rate_unread', '6000 MHz (XMP; base 4800 MHz)', '6000 mhz (xmp; base 4800 mhz)'),
            'joined' => $row('t_joined', 'FCLGA1700 (LGA 1700)', 'fclga1700'),
        ];
        $written = [];
        DB::listen(function (QueryExecuted $query) use (&$written): void {
            if (str_starts_with(strtolower($query->sql), 'update')) {
                $written[] = (int) end($query->bindings);
            }
        });
        $cells = fn (): array => array_map(fn (int $id): string => (string) DB::table('attribute_values')->where('id', $id)->value('normalized_value'), $ids);
        $before = $cells();
        $migration = require database_path('migrations/2026_12_27_100000_read_texts_without_their_notes.php');

        $migration->up();

        $after = [...$before, 'noted' => 'rdimm', 'cyrillic' => 'чёрный', 'thousands' => '5000 mah', 'noted thousands' => 'up to 1550000 iops', 'long' => rtrim(str_repeat('long word ', 25))];
        $this->assertSame($after, $cells());
        $this->assertEqualsCanonicalizing([$ids['noted'], $ids['cyrillic'], $ids['long'], $ids['thousands'], $ids['noted thousands']], $written);
        // The cells are the ones the values give themselves when they are saved, and nobody edited them: their time stays.
        foreach ($ids as $name => $id) {
            $value = AttributeValue::query()->findOrFail($id);
            $value->read($value->definition);
            $this->assertSame($after[$name], $value->normalized_value, $name);
        }
        $this->assertSame([$then], DB::table('attribute_values')->distinct()->pluck('updated_at')->all());
        $written = [];
        $migration->up();
        $this->assertSame([], $written);

        $migration->down();
        $this->assertSame([...$before, 'joined' => 'fclga1700 (lga 1700)'], $cells());
    }

    /** Every row of the filter, ticked on the storefront and in the admin's list, finds the products whose values stand in it. */
    private function assertEveryRowFindsWhatItCounts(string $key, int $products): void
    {
        $definition = $this->definition($key);
        // The admin's filters read the characteristics once a request.
        $this->app->forgetScopedInstances();
        $rows = AttributeValue::query()->where('attribute_definition_id', $definition->id)->get()
            ->groupBy('normalized_value')->map(fn ($same): array => $same->pluck('product_id')->sort()->values()->all());
        $options = collect($this->facet($this->catalog(['category' => 'ram']), $key)['options']);
        $this->assertSame($rows->keys()->map(strval(...))->sort(SORT_STRING)->values()->all(), $options->pluck('value')->sort(SORT_STRING)->values()->all());
        $this->assertSame($products, $options->sum('count'));
        foreach ($options as $option) {
            $this->assertCount($option['count'], $rows[$option['value']], $option['value']);
            $this->assertSame($rows[$option['value']], $this->ticked($key, $option['value']), $option['value']);
            $chosen = CharacteristicsFilter::chosen([$key => [$option['value']]]);
            $found = Product::query()->whereHas('variants', fn ($variants) => app(CatalogFilterQuery::class)->attributes($variants, $chosen))->orderBy('id')->pluck('id')->all();
            $this->assertSame($rows[$option['value']], $found, 'admin: '.$option['value']);
        }
    }

    /** @return list<int> the products a page with this value ticked lists */
    private function ticked(string $key, string $value): array
    {
        $filters = app(CatalogFacetBuilder::class)->normalize(['category' => 'ram', 'attributes' => [$key => [$value]]]);
        $products = Product::query()->visibleInCatalog();
        app(CatalogFilterQuery::class)->products($products, $filters);

        return $products->orderBy('products.id')->pluck('products.id')->all();
    }

    /**
     * A card of a memory module approved with these characteristics, as the bot brings them.
     *
     * @param  list<array{key: string, name: string, value: string}>  $specifications
     */
    private function approve(array $specifications): Product
    {
        $number = ++$this->sequence;
        $update = TelegramUpdate::create(['update_id' => 880200 + $number, 'telegram_user_id' => '42', 'chat_id' => '900', 'message_id' => $number,
            'text' => 'RAM fixture', 'payload' => [], 'status' => 'completed']);
        $run = AiRun::create(['telegram_update_id' => $update->id, 'provider' => 'openai', 'model' => 'test-fixture', 'status' => 'completed',
            'prompt' => 'RAM fixture', 'started_at' => now(), 'completed_at' => now()]);
        $page = 'https://source.example/m'.$number;
        $draft = ProductDraft::create(['telegram_update_id' => $update->id, 'ai_run_id' => $run->id, 'requested_by_telegram_user_id' => '42',
            'status' => 'pending_review', 'title' => 'Fixture module '.$number, 'brand' => 'Fixture', 'model' => 'FM-'.$number, 'description' => 'A memory module.',
            'product_type' => 'component', 'category' => 'ram', 'confidence' => 0.95, 'image_urls' => [],
            'specifications' => array_map(fn (array $row): array => [...$row, 'source_url' => $page, 'source_excerpt' => $row['value']], $specifications),
            'sources' => [['title' => 'Fixture', 'url' => $page]], 'primary_source_url' => $page, 'specifications_reconciled_source_url' => $page]);
        $draft->media()->create(['disk' => 'public', 'path' => 'drafts/'.$draft->id.'/a.webp', 'source_url' => $page.'.webp', 'role' => 'primary',
            'mime_type' => 'image/webp', 'width' => 2000, 'height' => 2000, 'file_size' => 1, 'checksum' => hash('sha256', $page),
            'verification_status' => 'verified', 'sort_order' => 0, 'is_primary' => true]);
        $product = app(ProductDraftWorkflow::class)->approve($draft->fresh());
        $product->update(['is_active' => true, 'status' => 'published', 'published_at' => now()]);
        $product->variants()->update(['price' => 1000 + $number, 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock', 'is_active' => true]);

        return $product->fresh();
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
}
