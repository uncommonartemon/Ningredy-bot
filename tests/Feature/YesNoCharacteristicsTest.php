<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Support\ProductTablePreferences;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalog\CategoryStandard;
use App\Services\Catalog\ProductAttributeFilters;
use App\Services\Catalog\ProductSearch;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use App\Services\Products\ManualProductAttributes;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-14: «Да» and «Нет» are not text. No characteristic of the catalog has the
 * yes/no type, so research writes a yes/no fact as free text with a tail of its own every time -
 * «No», «No (unbuffered)», «No — unbuffered» - and each tail was a row of every filter. A value
 * that begins with a yes/no word is that answer with an optional note: a filter has one «Да» and
 * one «Нет», the card shows the value as it was written. The reading itself is tested in YesNoTest,
 * the keeper's rules for the two cells in AttributeValueKeeperTest.
 */
class YesNoCharacteristicsTest extends TestCase
{
    use RefreshDatabase;

    private const array YES = ['cs' => 'Ano', 'uk' => 'Так', 'ru' => 'Да'];

    private const array NO = ['cs' => 'Ne', 'uk' => 'Ні', 'ru' => 'Нет'];

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // A value written from the chat asks for its translation and the keeper; neither is looked at here.
        Queue::fake();
    }

    public function test_a_bare_answer_in_any_language_and_case_is_written_yes_or_no_with_its_word_in_every_language(): void
    {
        $product = $this->memory([]);
        foreach (['да' => true, 'YES' => true, ' Так ' => true, 'ano' => true, 'True' => true, 'Yes.' => true, 'Yes,' => true,
            'НЕТ' => false, 'ні' => false, 'Ne' => false, 'false' => false, 'No' => false] as $written => $answer) {
            // The catalog's text is English, and the shop's languages get the fixed words at once: a bare answer never
            // waits for the translator, never shows English on a Czech page, and a translation given beside it gives way.
            $value = $this->write($product, 'ecc_memory', (string) $written, ['cs' => 'Ano?']);

            $this->assertSame([$answer ? 'Yes' : 'No', $answer ? 'yes' : 'no', $answer, $answer ? self::YES : self::NO],
                [$value->value, $value->normalized_value, $value->boolean_value, $value->translations], (string) $written);
            $value->delete();
        }
    }

    public function test_an_answer_with_a_note_stays_as_written_with_its_own_translations(): void
    {
        $product = $this->memory([]);
        $xmp = $this->write($product, 'xmp_support', 'Yes, XMP 3.0', ['cs' => 'Ano, XMP 3.0', 'uk' => 'Так, XMP 3.0']);
        $ecc = $this->write($product, 'ecc_memory', 'No (non-ECC)');
        $lit = $this->write($product, 'rgb_lighting', 'Да — подсветка RGB');

        // The note is a fact the card shows; the filter reads only the answer.
        $this->assertSame(['Yes, XMP 3.0', 'yes', true, ['cs' => 'Ano, XMP 3.0', 'uk' => 'Так, XMP 3.0']],
            [$xmp->value, $xmp->normalized_value, $xmp->boolean_value, $xmp->translations]);
        $this->assertSame(['No (non-ECC)', 'no', false, null], [$ecc->value, $ecc->normalized_value, $ecc->boolean_value, $ecc->translations]);
        $this->assertSame(['Да — подсветка RGB', 'yes', true], [$lit->value, $lit->normalized_value, $lit->boolean_value]);
        // Words that only begin like an answer are text, as before.
        foreach (['No OS' => 'no os', 'Non-ECC' => 'non-ecc', 'Not supported' => 'not supported', 'Нет данных' => 'нет данных', 'Yes/No' => 'yes/no'] as $written => $normalized) {
            $value = $this->write($product, 'other_'.(++$this->sequence), $written);
            $this->assertSame([$written, $normalized, null], [$value->value, $value->normalized_value, $value->boolean_value], $written);
        }
    }

    public function test_a_value_edited_away_from_an_answer_loses_it_and_one_edited_into_an_answer_takes_it(): void
    {
        $value = $this->write($this->memory([]), 'rgb_lighting', 'Yes');
        $state = fn (): array => [$value->fresh()->value, $value->fresh()->normalized_value, $value->fresh()->boolean_value, $value->fresh()->translations];
        $this->assertSame(['Yes', 'yes', true, self::YES], $state());

        // Edited the way the chat and the keeper edit, the value alone with the old cell still beside it.
        // A note is a text of its own: it waits for its translation rather than show the bare word's.
        $value->update(['value' => 'Yes — RGB halo']);
        $this->assertSame(['Yes — RGB halo', 'yes', true, null], $state());
        // «Yes» edited to «RGB» is no answer any more: it leaves the cell of «Да».
        $value->fresh()->update(['value' => 'RGB']);
        $this->assertSame(['RGB', 'rgb', null, null], $state());
        $value->fresh()->update(['value' => 'нет']);
        $this->assertSame(['No', 'no', false, self::NO], $state());
    }

    public function test_a_one_and_a_zero_are_an_answer_only_in_a_characteristic_of_the_yes_no_type(): void
    {
        $product = $this->memory([]);
        $this->booleanDefinition('wake_on_lan');
        $on = $this->write($product, 'wake_on_lan', '1');
        // «Number of slots: 1» is a number, never «Да».
        $slots = $this->write($product, 'memory_slots', '1');

        $this->assertSame(['Yes', 'yes', true, self::YES], [$on->value, $on->normalized_value, $on->boolean_value, $on->translations]);
        $this->assertSame(['1', '1', null], [$slots->value, $slots->normalized_value, $slots->boolean_value]);
        $on->update(['value' => '0']);
        $this->assertSame(['No', 'no', false], [$on->fresh()->value, $on->fresh()->normalized_value, $on->fresh()->boolean_value]);
    }

    public function test_the_chat_and_the_product_form_read_the_answer_by_the_same_rule(): void
    {
        $product = $this->memory([]);
        $service = app(DatabaseOperatorService::class);
        $chat = fn (string $key, string $value, array $more = []) => $service->execute($service->prepare([['action' => 'create', 'table' => 'attribute_values',
            'values' => ['attribute_definition_id' => $this->definition($key)->id, 'product_id' => $product->id, 'value' => $value, ...$more]]]));
        $this->booleanDefinition('wake_on_lan');
        $this->booleanDefinition('heat_spreader');
        $stored = fn (string $key): AttributeValue => AttributeValue::query()->where('product_id', $product->id)
            ->where('attribute_definition_id', $this->definition($key)->id)->sole();

        // The answer is the value's own: one given beside a value that says otherwise does not stay.
        $chat('xmp_support', 'Yes, XMP 3.0', ['boolean_value' => false]);
        $chat('wake_on_lan', '1');
        $chat('memory_slots', '1');
        try {
            $chat('heat_spreader', 'maybe');
            $this->fail('A characteristic of the yes/no type took a value that is no answer.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Yes', (string) ($exception->errors()['boolean_value'][0] ?? ''));
        }

        $this->assertSame(['Yes, XMP 3.0', 'yes', true], [$stored('xmp_support')->value, $stored('xmp_support')->normalized_value, $stored('xmp_support')->boolean_value]);
        $this->assertSame(['Yes', true], [$stored('wake_on_lan')->value, $stored('wake_on_lan')->boolean_value]);
        $this->assertSame(['1', null], [$stored('memory_slots')->value, $stored('memory_slots')->boolean_value]);
        $form = app(ManualProductAttributes::class);
        $answer = fn (string $key, string $value): ?bool => $form->normalize(['attribute_definition_id' => $this->definition($key)->id, 'value' => $value])['boolean_value'];
        $this->assertSame([false, true, false, null], [$answer('ecc_memory', 'No (non-ECC)'), $answer('ecc_memory', 'так'),
            $answer('heat_spreader', '0'), $answer('memory_slots', '0')]);
    }

    public function test_the_storefront_offers_one_yes_and_one_no_counting_every_spelling_named_by_their_own_words(): void
    {
        $no = collect(['No', 'No (unbuffered)', 'No — unbuffered', 'Нет, без буфера'])->map(fn (string $value): Product => $this->memory(['buffered' => $value]));
        collect(['Yes', 'Yes (registered)'])->each(fn (string $value): Product => $this->memory(['buffered' => $value]));
        $this->memory(['buffered' => 'Unbuffered']);
        $this->memory(['buffered' => 'Registered']);
        // A translation of a note belongs to its card: it must never name the filter's row.
        $this->stored($no[1], 'buffered')->update(['translations' => ['cs' => 'Ne (bez vyrovnávací paměti)']]);

        $options = collect($this->facet($this->catalog(['category' => 'ram']), 'buffered')['options']);

        // «Да» before «Нет», both before the other values; each counts every product that says it, however it says it.
        $this->assertSame([['yes', 'Yes', 2], ['no', 'No', 4], ['registered', 'Registered', 1], ['unbuffered', 'Unbuffered', 1]],
            $options->map(fn (array $option): array => [$option['value'], $option['label'], $option['count']])->all());
        $this->assertSame([self::YES, self::NO], [$options[0]['translations'], $options[1]['translations']]);
        $ticked = $this->catalog(['category' => 'ram', 'attributes' => ['buffered' => ['no']]]);
        $this->assertEqualsCanonicalizing($no->pluck('id')->all(), array_column($ticked['products']['data'], 'id'));
    }

    public function test_the_admin_names_yes_and_no_in_its_own_language_and_filters_by_them(): void
    {
        $this->admin();
        $no = collect(['No', 'No (unbuffered)', 'No — unbuffered'])->map(fn (string $value): Product => $this->memory(['buffered' => $value]));
        $yes = $this->memory(['buffered' => 'Yes (registered)']);
        $plain = $this->memory(['buffered' => 'Unbuffered']);
        $ram = (int) Category::query()->where('slug', 'ram')->value('id');

        foreach (['ru' => ['Да', 'Нет'], 'cs' => ['Ano', 'Ne'], 'uk' => ['Так', 'Ні'], 'en' => ['Yes', 'No']] as $locale => [$yesWord, $noWord]) {
            app()->setLocale($locale);
            $this->assertSame(['yes' => $yesWord, 'no' => $noWord, 'unbuffered' => 'Unbuffered'], (new ProductAttributeFilters)->forCategory($ram)['buffered']['options'], $locale);
            $this->assertSame($noWord, (new ProductAttributeFilters)->optionName('buffered', 'no'), $locale);
        }
        // The admin's dictionary has a «Нет» of its own, and there it means «not in stock».
        app()->setLocale('cs');
        $this->assertSame('Ne', (new ProductAttributeFilters)->optionName('buffered', 'no'));
        $this->assertNotSame(__('Нет'), (new ProductAttributeFilters)->optionName('buffered', 'no'));
        app()->setLocale('ru');

        Livewire::test(ListProducts::class)
            ->set('tableDeferredFilters.category_id.value', (string) $ram)
            ->set('tableDeferredFilters.characteristics.buffered', ['no'])
            ->call('applyTableFilters')
            ->assertCanSeeTableRecords($no->all())->assertCanNotSeeTableRecords([$yes, $plain])
            ->assertSee('Buffered: Нет');
    }

    public function test_an_address_made_before_ticks_the_answer_its_old_spelling_stands_for(): void
    {
        $no = collect(['No', 'No (unbuffered)'])->map(fn (string $value): Product => $this->memory(['buffered' => $value]));
        $this->memory(['buffered' => 'Yes']);
        $this->memory(['buffered' => 'Unbuffered']);
        // A link or a bookmark kept from before names a filter's row as it was then.
        $requested = ['category' => 'ram', 'attributes' => ['buffered' => ['no (unbuffered)', 'No — unbuffered']]];

        $page = $this->get('/catalog?'.http_build_query($requested))->assertOk()->viewData('page');

        parse_str((string) parse_url($page['url'], PHP_URL_QUERY), $query);
        $this->assertSame(['no'], $query['attributes']['buffered']);
        $this->assertSame(['buffered' => ['no']], $page['props']['filters']['attributes']);
        $this->assertEqualsCanonicalizing($no->pluck('id')->all(), array_column($page['props']['products']['data'], 'id'));
        // One «Нет», ticked, and no row of the old spelling beside it.
        $this->assertSame(['yes', 'no', 'unbuffered'], collect($this->facet($page['props'], 'buffered')['options'])->pluck('value')->all());
    }

    public function test_a_table_filter_saved_before_still_opens_and_filters_by_the_answer(): void
    {
        $user = $this->admin();
        $no = collect(['No', 'No (unbuffered)'])->map(fn (string $value): Product => $this->memory(['buffered' => $value]));
        $yes = $this->memory(['buffered' => 'Yes']);
        $ram = (string) Category::query()->where('slug', 'ram')->value('id');
        // Saved before «Да» and «Нет» were one row each: the old spelling of the row that was ticked.
        $user->forceFill(['product_table_filters' => ['category_id' => ['value' => $ram], 'characteristics' => ['buffered' => ['no (unbuffered)']]]])->save();

        $this->assertSame(['buffered' => ['no']], ProductTablePreferences::normalize($user->fresh()->product_table_filters)['characteristics']);
        Livewire::test(ListProducts::class)
            ->assertSet('tableFilters.characteristics.buffered', ['no'])
            ->assertCanSeeTableRecords($no->all())->assertCanNotSeeTableRecords([$yes])
            ->assertSee('Buffered: Нет');
        $this->assertSame(['no'], $user->fresh()->product_table_filters['characteristics']['buffered']);
    }

    public function test_a_product_is_found_by_the_note_of_its_answer_as_before(): void
    {
        $xmp = $this->memory(['xmp_support' => 'Yes, XMP 3.0']);
        $this->memory(['xmp_support' => 'Yes']);
        $dark = $this->memory(['rgb_lighting' => 'Нет (без подсветки)']);
        $storefront = fn (string $search): array => collect($this->catalog(['search' => $search])['products']['data'])->pluck('id')->sort()->values()->all();
        $admin = fn (string $search): array => app(ProductSearch::class)->apply(Product::query(), $search)->orderBy('id')->pluck('id')->all();

        // The cell of an answer is only «yes»; the words are read where the card writes them, also without their spaces,
        // and in any case of any alphabet.
        foreach (['storefront' => $storefront, 'admin' => $admin] as $where => $found) {
            $this->assertSame([$xmp->id], $found('xmp3.0'), $where);
            $this->assertSame([$xmp->id], $found('XMP 3.0'), $where);
            $this->assertSame([$dark->id], $found('БЕЗПОДСВЕТКИ'), $where);
            $this->assertSame([], $found('xmp2.0'), $where);
        }
        $this->assertSame('Xmp support: Yes, XMP 3.0', app(ProductSearch::class)->reasons(Product::query()->whereKey($xmp->id)->get(), 'xmp3.0')[$xmp->id] ?? null);
    }

    public function test_the_standard_keeps_an_answer_with_its_note_and_never_finds_a_yes_no_word_inside_another(): void
    {
        $standard = app(CategoryStandard::class);
        $written = fn (string $value, string $example): string => $standard->standardValue($this->definition('xmp_support'), $value, $example);

        // A form's «Yes / No» asks for the answer; the note after it is a fact the card shows.
        $this->assertSame('Yes, XMP 3.0', $written('Yes, XMP 3.0', 'Yes / No'));
        $this->assertSame('No (non-ECC)', $written('No (non-ECC)', 'Yes / No'));
        $this->assertSame('Yes; five customizable RGB zones', $written('Yes; five customizable RGB zones', 'Да / Нет'));
        $this->assertSame('No', $written('No', 'Yes / No'));
        // A bare answer in another language is left to the value, which writes it as the catalog does.
        $this->assertSame('да', $written('да', 'Yes / No'));
        // «Tech-no-logy», «No-kia» and «Not supported» hold the letters of «No», not the answer.
        foreach (['Kingston Technology', 'Nokia', 'Not supported', 'None', 'Yesterday'] as $value) {
            $this->assertSame($value, $written($value, 'Yes / No'), $value);
            $this->assertNull(CategoryStandard::variant($value, ['Yes', 'No']), $value);
        }
        $this->assertSame('No', CategoryStandard::variant('No (non-ECC)', ['Yes', 'No']));
        $this->assertSame('Да', CategoryStandard::variant('Yes, XMP 3.0', ['Да', 'Нет']));
        // Any other word is found inside a value as the standard always found it.
        $this->assertSame('Unbuffered', $written('No (unbuffered)', 'Unbuffered / Registered'));
        $this->assertSame('SO-DIMM', $written('SO-DIMM DDR4', 'DIMM / SO-DIMM'));
    }

    public function test_the_migration_reads_every_value_again_and_down_gives_back_what_can_be_told_apart(): void
    {
        $this->booleanDefinition('wake_on_lan');
        $then = now()->subMonth()->startOfSecond()->toDateTimeString();
        // Rows as the catalog held them before the rule, written with plain queries: every spelling its own lowered cell.
        $row = fn (string $key, string $value, ?array $translations = null, ?bool $answer = null): int => DB::table('attribute_values')->insertGetId([
            'attribute_definition_id' => $this->definition($key)->id, 'product_id' => $this->memory([])->id, 'value' => $value,
            'normalized_value' => mb_strtolower(trim($value)), 'boolean_value' => $answer,
            'translations' => $translations === null ? null : json_encode($translations, JSON_UNESCAPED_UNICODE), 'created_at' => $then, 'updated_at' => $then]);
        $noted = $row('buffered', 'No (unbuffered)', ['cs' => 'Ne (bez vyrovnávací paměti)']);
        $russian = $row('ecc_memory', 'Нет, без ECC');
        $lowered = $row('rgb_lighting', 'да');
        $stated = $row('xmp_support', 'YES', ['cs' => 'ANO', 'uk' => '']);
        $digit = $row('wake_on_lan', '1', null, true);
        $number = $row('memory_slots', '1');
        $text = $row('operating_system', 'No OS');
        $stray = $row('lighting_kind', 'RGB', null, true);
        $written = [];
        DB::listen(function (QueryExecuted $query) use (&$written): void {
            if (str_starts_with(strtolower($query->sql), 'update')) {
                $written[] = (int) end($query->bindings);
            }
        });
        $read = function (int $id): array {
            $row = DB::table('attribute_values')->find($id);

            return [$row->value, $row->normalized_value, $row->boolean_value === null ? null : (bool) $row->boolean_value,
                $row->translations === null ? null : json_decode($row->translations, true)];
        };
        $migration = require database_path('migrations/2026_12_14_120000_read_yes_and_no_as_answers.php');

        $migration->up();

        $this->assertSame(['No (unbuffered)', 'no', false, ['cs' => 'Ne (bez vyrovnávací paměti)']], $read($noted));
        $this->assertSame(['Нет, без ECC', 'no', false, null], $read($russian));
        // A bare word is written as the catalog writes it; a translation somebody stated stays, a missing one is added.
        $this->assertSame(['Yes', 'yes', true, self::YES], $read($lowered));
        $this->assertSame(['Yes', 'yes', true, ['cs' => 'ANO', 'uk' => 'Так', 'ru' => 'Да']], $read($stated));
        $this->assertSame(['Yes', 'yes', true, self::YES], $read($digit));
        $this->assertSame(['1', '1', null, null], $read($number));
        $this->assertSame(['No OS', 'no os', null, null], $read($text));
        // A value that is no answer gives none, whatever was stored beside it.
        $this->assertSame(['RGB', 'rgb', null, null], $read($stray));
        // Only the rows that change are written, and nobody edited them: their time stays.
        $this->assertEqualsCanonicalizing([$noted, $russian, $lowered, $stated, $digit, $stray], $written);
        $this->assertSame([$then], DB::table('attribute_values')->distinct()->pluck('updated_at')->all());
        $written = [];
        $migration->up();
        $this->assertSame([], $written);

        $migration->down();

        // Each spelling is its own cell again, lowered in PHP: SQLite's own lower() leaves «Н» as it is.
        $this->assertSame(['No (unbuffered)', 'no (unbuffered)', null], array_slice($read($noted), 0, 3));
        $this->assertSame(['Нет, без ECC', 'нет, без ecc', null], array_slice($read($russian), 0, 3));
        // What cannot be told apart stays: the bare word's old spelling, and the answer of the yes/no type.
        $this->assertSame(['Yes', 'yes', null], array_slice($read($lowered), 0, 3));
        $this->assertSame(['Yes', 'yes', true], array_slice($read($digit), 0, 3));
        $this->assertSame(['1', '1', null, null], $read($number));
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

    /** @param  array<string, string>  $values  key => value, written on the product */
    private function memory(array $values): Product
    {
        $number = ++$this->sequence;
        $product = Product::query()->create(['title' => 'Memory module '.$number, 'category_id' => Category::query()->where('slug', 'ram')->value('id'),
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);
        $product->variants()->create(['condition' => 'new', 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock',
            'is_default' => true, 'is_active' => true, 'price' => 1000]);
        foreach ($values as $key => $value) {
            $this->write($product, $key, $value);
        }

        return $product;
    }

    private function write(Product $product, string $key, string $value, ?array $translations = null): AttributeValue
    {
        // A kind is filtered by its form's characteristics (decision of 2026-12-17): what is written stands in the form.
        $product->category->standardSource('form')?->attributeDefinitions()->syncWithoutDetaching([$this->definition($key)->id => ['is_default' => true]]);

        return AttributeValue::query()->create(['attribute_definition_id' => $this->definition($key)->id, 'product_id' => $product->id,
            'value' => $value, 'translations' => $translations])->fresh();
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

    private function booleanDefinition(string $key): AttributeDefinition
    {
        return AttributeDefinition::query()->create(['key' => $key, 'label' => ucfirst(str_replace('_', ' ', $key)), 'data_type' => 'boolean',
            'is_filterable' => true, 'is_variant' => false]);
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
