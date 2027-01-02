<?php

namespace Tests\Feature;

use App\Exceptions\CorrectionFailedException;
use App\Jobs\TranslateProductText;
use App\Models\AiRun;
use App\Models\AttributeDefinition;
use App\Models\AttributeGroup;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\ProductVariant;
use App\Models\TelegramUpdate;
use App\Services\Catalog\CatalogCorrections;
use App\Services\Catalog\CatalogNames;
use App\Services\Catalog\CategoryStandard;
use App\Services\Products\CardTranslationState;
use App\Services\Products\ManualProductAttributes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/**
 * Decision of 2026-12-19: the catalog is corrected by a reviewed list «was → becomes», applied by one command line by
 * line. Every line says what it expects to find and is checked against the catalog when its turn comes; what does not
 * match is skipped with the reason, nothing is guessed. Without --apply the list is only shown, from a transaction that
 * is taken back: lines that depend on each other show their true result, and nothing is written or queued. Every change
 * goes through the models and services the admin uses, so a corrected value is the same as one typed into the admin.
 */
class CatalogCorrectionsTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_every_kind_of_line_is_shown_without_apply_written_with_it_and_changes_nothing_the_second_time(): void
    {
        [$plan, $first, $second, $moved] = $this->everyKind();
        $before = $this->snapshot();

        $shown = $this->corrections($plan);

        // The same list with what each line would change; nothing of it is written and nothing is queued.
        $this->assertSame([], $shown['skipped']);
        $this->assertSame($before, $this->snapshot());
        Queue::assertNothingPushed();
        $this->assertContains('Товар '.$moved->id.' «'.$moved->title.'»: components → other-tech', $this->said($shown));
        $this->assertContains('Товар '.$first->id.' · data_rate: «DDR4-3200» → «3200 MT/s»', $this->said($shown));
        $this->assertContains('Товар '.$second->id.' · heatsink → heat_spreader: «Yes, aluminium»', $this->said($shown));
        $this->assertContains('Товар '.$first->id.' · warranty_note: «Lifetime» удалено', $this->said($shown));
        $this->assertContains('Товар '.$second->id.' · module_count: + «2»', $this->said($shown));
        $this->assertContains('Оперативная память · Buffered: «No (unbuffered)» → «Unbuffered» (1)', $this->said($shown));
        $this->assertContains('memory_size → ram: перенесено значений 1, отброшено 1 (у товара были обе)', $this->said($shown));
        $this->assertContains('memory_timings: в фильтрах — нет; группа — Memory; названия: ru «Тайминги»', $this->said($shown));
        $this->assertContains('Группа «Memory»: ru «Память»', $this->said($shown));
        // The join before it made both modules «Unbuffered»: the translation is shown for the two rows it will reach.
        $this->assertContains('buffered · «Unbuffered»: cs «Nebufferovaná», uk «Небуферизована» (2)', $this->said($shown));
        $this->assertContains('Категория «empty-shelf» удалена', $this->said($shown));
        $this->assertContains('«WD» → «Western Digital»: товаров 1; «WD» осталось другим написанием «Western Digital»', $this->said($shown));

        $applied = $this->corrections($plan, apply: true);

        $this->assertSame($this->said($shown), $this->said($applied));
        $this->assertSame('other-tech', $moved->fresh()->category->slug);
        $this->assertSame('3200 MT/s', $this->value($first, 'data_rate')->value);
        $this->assertSame(['cs' => 'Ano, XMP 3.0', 'uk' => 'Так, XMP 3.0'], $this->value($first, 'xmp_support')->translations);
        $this->assertNull($this->value($first, 'warranty_note'));
        $this->assertSame('Yes, aluminium', $this->value($second, 'heat_spreader')->value);
        $this->assertNull($this->value($second, 'heatsink'));
        $this->assertSame('2', $this->value($second, 'module_count')->value);
        $this->assertSame(['Unbuffered', 'Unbuffered'], [$this->value($first, 'buffered')->value, $this->value($second, 'buffered')->value]);
        $this->assertSame(['cs' => 'Nebufferovaná', 'uk' => 'Небуферизована'], $this->value($second, 'buffered')->translations);
        $this->assertNull(AttributeDefinition::query()->where('key', 'memory_size')->first());
        $this->assertSame(['16 GB', '32 GB'], [$this->value($first, 'ram')->value, $this->value($second, 'ram')->value]);
        $timings = AttributeDefinition::query()->where('key', 'memory_timings')->sole();
        $this->assertFalse($timings->is_filterable);
        $this->assertSame('Memory', $timings->group?->name);
        $this->assertSame('Тайминги', $timings->translations['ru']);
        $this->assertSame('Память', AttributeGroup::query()->where('name', 'Memory')->sole()->translations['ru']);
        $form = collect(app(CategoryStandard::class)->formRows($this->category('ram')));
        $this->assertSame('3200 MT/s', $form->firstWhere('attribute_definition_id', $this->definition('data_rate')->id)['example']);
        $this->assertSame(['mpn', 'ram', 'module_count', 'memory_type', 'data_rate'], $this->formKeys('ram'));
        $this->assertSame('other-tech', Category::query()->where('slug', 'monitors-2')->sole()->parent->slug);
        $this->assertSame('Monitors', Category::query()->where('slug', 'monitors-2')->sole()->translations->firstWhere('locale', 'en')?->name);
        $this->assertNull(Category::query()->where('slug', 'empty-shelf')->first());
        $this->assertSame('A module.', $first->fresh()->description);
        $this->assertSame('Western Digital', $first->fresh()->brand->name);
        $this->assertNull(Brand::query()->where('name', 'WD')->first());
        // A value rewritten without its translations is translated afterwards, once for each product that lacks one.
        Queue::assertPushed(TranslateProductText::class, 2);
        Queue::assertPushed(TranslateProductText::class, fn (TranslateProductText $job): bool => $job->productId === $first->id);
        Queue::assertPushed(TranslateProductText::class, fn (TranslateProductText $job): bool => $job->productId === $second->id);

        $after = $this->snapshot();
        $again = $this->corrections($plan, apply: true);

        // Running the applied list again changes nothing and says so line by line.
        $this->assertSame([], $again['done']);
        $this->assertCount(count($applied['done']), $again['skipped']);
        $this->assertSame($after, $this->snapshot());
        Queue::assertPushed(TranslateProductText::class, 2);
        $this->assertContains('товар #'.$moved->id.' уже в «other-tech»', $this->said($again, 'skipped'));
        $this->assertContains('значение #'.$this->value($first, 'data_rate')->id.' уже «3200 MT/s»', $this->said($again, 'skipped'));
        $this->assertContains('«WD» уже написание бренда «Western Digital»', $this->said($again, 'skipped'));
    }

    public function test_a_line_that_no_longer_matches_the_catalog_is_skipped_with_its_reason(): void
    {
        [$plan, $first, $second, $moved] = $this->everyKind();
        // Since the list was written: a value was edited, a product moved, a spelling went, an example changed.
        $this->value($first, 'data_rate')->update(['value' => 'DDR4-2933']);
        $moved->update(['category_id' => $this->category('ram')->id]);
        $this->value($second, 'buffered')->update(['value' => 'Registered']);
        $this->example('ram', 'data_rate', '2933 MT/s');
        $plan['merges'][] = ['id' => 'same', 'from_key' => 'ram', 'into_key' => 'ram'];
        $plan['joins'][] = ['id' => 'equal', 'category' => 'ram', 'key' => 'buffered', 'from' => 'Unbuffered', 'to' => 'Unbuffered'];
        $plan['characteristics'][] = ['id' => 'no-group', 'key' => 'memory_timings', 'group' => 'Gone'];
        $plan['groups'][] = ['id' => 'gone-group', 'name' => 'Gone', 'ru' => 'Нет'];
        $plan['translations'][] = ['id' => 'no-rows', 'key' => 'buffered', 'value' => 'Fully buffered', 'cs' => 'Plně bufferovaná', 'uk' => 'Повністю буферизована'];
        $plan['form'][] = ['id' => 'not-there', 'category' => 'ram', 'key' => 'heat_spreader', 'do' => 'remove'];
        $plan['categories'][] = ['id' => 'gone-category', 'slug' => 'tablets', 'do' => 'delete'];
        $plan['texts'][] = ['id' => 'gone-piece', 'product' => $first->id, 'field' => 'title', 'language' => 'en', 'find' => 'Corsair', 'to' => 'Kingston'];
        $plan['brands'][] = ['id' => 'gone-brand', 'brand' => 'Hynix', 'into' => 'SK hynix'];
        $plan['brands'][] = ['id' => 'one-brand', 'brand' => 'Western Digital', 'into' => 'Western Digital'];

        $result = $this->corrections($plan, apply: true);

        $skipped = array_column($result['skipped'], 'text', 'line');
        $this->assertSame('товар #'.$moved->id.' стоит в «ram», а в списке — «components»', $skipped['place']);
        $this->assertSame('значение #'.$this->value($first, 'data_rate')->id.' сейчас «DDR4-2933», а в списке — «DDR4-3200»', $skipped['write']);
        $this->assertSame('в категории нет значения «No (unbuffered)»', $skipped['join']);
        $this->assertSame('пример сейчас «2933 MT/s», а в списке — «DDR4-3200 MHz»', $skipped['example']);
        $this->assertSame('это одна и та же характеристика', $skipped['same']);
        $this->assertSame('обе стороны одинаковы', $skipped['equal']);
        $this->assertSame('нет группы «Gone»', $skipped['no-group']);
        $this->assertSame('нет группы «Gone»', $skipped['gone-group']);
        $this->assertSame('нет значений «Fully buffered» у «buffered»', $skipped['no-rows']);
        $this->assertSame('«heat_spreader» не в форме «ram»', $skipped['not-there']);
        $this->assertSame('нет категории «tablets»', $skipped['gone-category']);
        $this->assertSame('в тексте нет «Corsair»', $skipped['gone-piece']);
        $this->assertSame('нет бренда «Hynix»', $skipped['gone-brand']);
        $this->assertSame('это один и тот же бренд', $skipped['one-brand']);
        // What still matched was applied.
        $this->assertSame('2', $this->value($second, 'module_count')->value);
        $this->assertSame('DDR4-2933', $this->value($first, 'data_rate')->value);
    }

    public function test_a_line_a_reader_did_not_confirm_is_left_out_by_its_verdict(): void
    {
        [$plan, $first, $second] = $this->everyKind();
        $plan['values'][0]['verdict'] = 'doubtful';
        $plan['joins'][0]['verdict'] = ['reader' => 'second', 'says' => 'no'];
        $plan['brands'][0]['verdict'] = 'confirmed';

        $result = $this->corrections($plan, apply: true);

        $this->assertSame([['list' => 'values', 'line' => 'write', 'text' => 'решение «doubtful»'],
            ['list' => 'joins', 'line' => 'join', 'text' => 'решение «{"reader":"second","says":"no"}»']], $result['left_out']);
        $this->assertSame('DDR4-3200', $this->value($first, 'data_rate')->value);
        $this->assertSame('No (unbuffered)', $this->value($second, 'buffered')->value);
        // A confirmed line, and a line without a verdict, are applied.
        $this->assertSame('Western Digital', $first->fresh()->brand->name);
        $this->assertSame('2', $this->value($second, 'module_count')->value);
    }

    public function test_lines_that_depend_on_each_other_show_their_true_result_and_nothing_is_written(): void
    {
        $components = $this->category('components');
        $empty = Category::query()->create(['name' => 'Мониторы', 'slug' => 'monitors', 'parent_id' => $components->id, 'product_type_affinity' => 'other']);
        $shelf = Category::query()->create(['name' => 'Мониторы', 'slug' => 'monitors-2', 'parent_id' => $components->id, 'product_type_affinity' => 'other']);
        $monitor = $this->product('components', ['display' => '27 in IPS']);
        $processor = $this->product('cpu', ['memory_type' => 'DDR4-2666']);
        $drives = [$this->product('ssd', ['interface' => 'NVMe, PCIe 4.0 x2']), $this->product('ssd', ['interface' => 'PCIe 4.0 x2 NVMe'])];
        $plan = [
            'places' => [['id' => 'place', 'product' => $monitor->id, 'from' => 'components', 'to' => 'monitors-2']],
            // The speed goes to its own characteristic; only then has the type room for a value of its own.
            'values' => [
                ['id' => 'move', 'value_id' => $this->value($processor, 'memory_type')->id, 'product' => $processor->id, 'key' => 'memory_type',
                    'value' => 'DDR4-2666', 'do' => 'move', 'into' => 'memory_speed'],
                ['id' => 'add', 'product' => $processor->id, 'do' => 'add', 'key' => 'memory_type', 'to' => 'DDR4', 'cs' => 'DDR4', 'uk' => 'DDR4'],
            ],
            // A spelling made by the first line is joined into by the second.
            'joins' => [
                ['id' => 'rename', 'category' => 'ssd', 'key' => 'interface', 'from' => 'NVMe, PCIe 4.0 x2', 'to' => 'PCIe 4.0 x2', 'rename' => true,
                    'cs' => 'PCIe 4.0 x2', 'uk' => 'PCIe 4.0 x2'],
                ['id' => 'join', 'category' => 'ssd', 'key' => 'interface', 'from' => 'PCIe 4.0 x2 NVMe', 'to' => 'PCIe 4.0 x2'],
            ],
            'form' => [['id' => 'form', 'category' => 'monitors-2', 'key' => 'panel_type', 'do' => 'add', 'example' => 'IPS']],
            // The empty category frees its address for the other one.
            'categories' => [
                ['id' => 'move-category', 'slug' => 'monitors-2', 'parent' => 'other-tech', 'en' => 'Monitors'],
                ['id' => 'delete', 'slug' => 'monitors', 'do' => 'delete'],
                ['id' => 'readdress', 'slug' => 'monitors-2', 'new_slug' => 'monitors'],
            ],
        ];
        $this->definition('memory_speed');
        $this->definition('panel_type');
        $before = $this->snapshot();

        $shown = $this->corrections($plan);

        $this->assertSame([], $shown['skipped']);
        $this->assertCount(9, $shown['done']);
        $this->assertContains('Товар '.$processor->id.' · memory_type: + «DDR4»', $this->said($shown));
        $this->assertContains('SSD-накопители · Интерфейс: «PCIe 4.0 x2 NVMe» → «PCIe 4.0 x2» (1)', $this->said($shown));
        $this->assertContains('Категория «monitors-2»: адрес «monitors-2» → «monitors»', $this->said($shown));
        $this->assertSame($before, $this->snapshot());
        $this->assertNotNull($empty->fresh());
        Queue::assertNothingPushed();

        $this->corrections($plan, apply: true);

        $this->assertSame($shelf->id, Category::query()->where('slug', 'monitors')->sole()->id);
        $this->assertSame('monitors', $monitor->fresh()->category->slug);
        $this->assertSame('other-tech', $shelf->fresh()->parent->slug);
        $this->assertSame(['panel_type'], $this->formKeys('monitors'));
        $this->assertSame(['DDR4-2666', 'DDR4'], [$this->value($processor, 'memory_speed')->value, $this->value($processor, 'memory_type')->value]);
        $this->assertSame(['PCIe 4.0 x2', 'PCIe 4.0 x2'], [$this->value($drives[0], 'interface')->value, $this->value($drives[1], 'interface')->value]);
        $this->assertSame(['cs' => 'PCIe 4.0 x2', 'uk' => 'PCIe 4.0 x2'], $this->value($drives[1], 'interface')->translations);
    }

    public function test_a_line_that_throws_takes_the_whole_list_back_and_is_named(): void
    {
        [$plan, $first] = $this->everyKind();
        $plan['values'][] = ['id' => 'boom', 'value_id' => $this->value($first, 'xmp_support')->id, 'product' => $first->id, 'key' => 'xmp_support',
            'value' => 'Yes, XMP 3.0', 'do' => 'write', 'to' => 'Boom'];
        AttributeValue::saving(function (AttributeValue $value): void {
            throw_if($value->value === 'Boom', RuntimeException::class, 'the disk is full');
        });
        $before = $this->snapshot();

        [$code, $output] = $this->command($plan, apply: true);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Строка boom (Значения) не выполнилась: the disk is full', $output);
        $this->assertStringContainsString('Ничего не записано: весь список отменён.', $output);
        // The lines before it were written in the same transaction and went back with it.
        $this->assertSame($before, $this->snapshot());
        Queue::assertNothingPushed();
        $this->expectException(CorrectionFailedException::class);
        app(CatalogCorrections::class)->run($plan, false);
    }

    public function test_a_value_is_written_moved_added_and_translated_as_the_admin_writes_it(): void
    {
        $this->definition('cache', ['data_type' => 'number', 'default_unit' => 'MB']);
        $this->definition('memory_kit');
        $this->definition('ecc_memory');
        $this->definition('memory_channels', ['data_type' => 'number']);
        $board = $this->product('components', ['cache' => '36', 'memory_kit' => '2 × 16', 'ecc_memory' => 'Supported',
            'storage' => '4 × M.2 slots and 4 × SATA 6 Gb/s ports', 'memory_channels' => 'Dual channel'], ['card_attribute_keys' => ['storage', 'cache']]);
        $several = $this->product('components');
        $several->variants()->create(['name' => 'Second', 'condition' => 'new', 'currency' => 'CZK', 'price' => 1100, 'is_active' => true]);
        $plan = ['values' => [
            // Only the unit. A bare number is read with its unit, so «36 MB» is a new text and waits for the translator;
            // a text that is read without it keeps its translations.
            ['id' => 'unit', 'value_id' => $this->value($board, 'cache')->id, 'product' => $board->id, 'key' => 'cache', 'value' => '36', 'do' => 'write',
                'to' => '36', 'unit' => 'MB'],
            ['id' => 'kit', 'value_id' => $this->value($board, 'memory_kit')->id, 'product' => $board->id, 'key' => 'memory_kit', 'value' => '2 × 16',
                'do' => 'write', 'to' => '2 × 16', 'unit' => 'GB'],
            // A yes/no answer is written as the catalog writes one, with its word in every language.
            ['id' => 'answer', 'value_id' => $this->value($board, 'ecc_memory')->id, 'product' => $board->id, 'key' => 'ecc_memory', 'value' => 'Supported',
                'do' => 'write', 'to' => 'yes'],
            ['id' => 'number', 'value_id' => $this->value($board, 'memory_channels')->id, 'product' => $board->id, 'key' => 'memory_channels',
                'value' => 'Dual channel', 'do' => 'write', 'to' => '2'],
            ['id' => 'move', 'value_id' => $this->value($board, 'storage')->id, 'product' => $board->id, 'key' => 'storage',
                'value' => '4 × M.2 slots and 4 × SATA 6 Gb/s ports', 'do' => 'move', 'into' => 'storage_slots', 'to' => '4 × M.2 slots', 'unit' => null,
                'cs' => '4 × slot M.2', 'uk' => '4 × слот M.2', 'de' => '4 × M.2-Steckplätze', 'ru' => '4 × слота M.2'],
            ['id' => 'add', 'product' => $board->id, 'do' => 'add', 'key' => 'motherboard_sata_connectors', 'to' => '4', 'unit' => null],
            // A characteristic that tells configurations apart goes to the configuration, as the admin's form keeps it.
            ['id' => 'variant', 'product' => $board->id, 'do' => 'add', 'key' => 'screen_size', 'to' => '27'],
            ['id' => 'which', 'product' => $several->id, 'do' => 'add', 'key' => 'screen_size', 'to' => '27'],
            ['id' => 'czech', 'product' => $several->id, 'do' => 'add', 'key' => 'motherboard_sata_connectors', 'to' => 'Four ports', 'cs' => 'Четыре'],
        ]];
        $this->definition('storage_slots');
        $this->definition('motherboard_sata_connectors', ['data_type' => 'number']);
        $this->value($board, 'cache')->update(['translations' => ['cs' => '36', 'uk' => '36']]);
        $this->value($board, 'memory_kit')->update(['translations' => ['cs' => '2 × 16', 'uk' => '2 × 16']]);

        $result = $this->corrections($plan, apply: true);

        $cache = $this->value($board, 'cache');
        $this->assertSame(['36', 'MB', '36.0000', null], [$cache->value, $cache->unit, $cache->numeric_value, $cache->translations]);
        $kit = $this->value($board, 'memory_kit');
        $this->assertSame(['2 × 16', 'GB', ['cs' => '2 × 16', 'uk' => '2 × 16']], [$kit->value, $kit->unit, $kit->translations]);
        $this->assertContains('Товар '.$board->id.' · cache: «36» → «36» MB', $this->said($result));
        $answer = $this->value($board, 'ecc_memory');
        $this->assertSame(['Yes', 'yes', true, 'Ano', 'Так'], [$answer->value, $answer->normalized_value, $answer->boolean_value,
            $answer->translations['cs'], $answer->translations['uk']]);
        $this->assertSame('2.0000', $this->value($board, 'memory_channels')->numeric_value);
        $slots = $this->value($board, 'storage_slots');
        // The languages the shop translates into are taken; another is not, and the translator is not waited for in them.
        $this->assertSame(['4 × M.2 slots', null, ['cs' => '4 × slot M.2', 'uk' => '4 × слот M.2']], [$slots->value, $slots->unit, $slots->translations]);
        $this->assertNotContains('value.'.$slots->id, array_keys(app(CardTranslationState::class)->missing($board->fresh())));
        $this->assertNull($this->value($board, 'storage'));
        // The card no longer shows a characteristic the product lost: the moved value is shown in its place.
        $this->assertSame(['storage_slots', 'cache'], $board->fresh()->card_attribute_keys);
        $this->assertSame([$board->id, null], [$this->value($board, 'motherboard_sata_connectors')->product_id, $this->value($board, 'motherboard_sata_connectors')->product_variant_id]);
        $this->assertSame('4.0000', $this->value($board, 'motherboard_sata_connectors')->numeric_value);
        $size = $this->value($board, 'screen_size');
        $this->assertSame([null, $board->variants()->sole()->id, 'inch'], [$size->product_id, $size->product_variant_id, $size->unit]);
        $skipped = array_column($result['skipped'], 'text', 'line');
        $this->assertSame('«screen_size» различает конфигурации, а у товара #'.$several->id.' их 2: не ясно, чья это строка', $skipped['which']);
        $this->assertSame('перевод на cs «Четыре» не годится как перевод', $skipped['czech']);
        $this->assertNull($this->value($several, 'motherboard_sata_connectors'));
    }

    public function test_a_new_text_keeps_the_translations_given_with_it_and_loses_the_ones_nobody_gave(): void
    {
        $same = ['cs' => 'Hliník, černý', 'uk' => 'Алюміній, чорний'];
        $product = $this->product('ram', ['heat_spreader' => 'Aluminium,black', 'finish_note' => 'Aluminium,black']);
        // Everything else of the card is translated: only a value can ask for the translator.
        foreach (['heat_spreader', 'finish_note'] as $key) {
            $this->definition($key)->update(['translations' => ['en' => 'Name', 'cs' => 'Název', 'uk' => 'Назва', 'ru' => 'Имя']]);
        }
        foreach (Category::query()->get() as $category) {
            foreach (['en' => 'Shelf', 'cs' => 'Police', 'uk' => 'Полиця'] as $locale => $name) {
                $category->translations()->updateOrCreate(['locale' => $locale], ['name' => $name]);
            }
        }
        $product->forceFill(['translations' => ['cs' => ['title' => 'Modul', 'description' => 'Modul.'], 'uk' => ['title' => 'Модуль', 'description' => 'Модуль.']]])->saveQuietly();
        AttributeValue::query()->update(['translations' => json_encode($same)]);
        $line = fn (string $key): array => ['id' => $key, 'do' => 'write', 'product' => $product->id, 'key' => $key, 'value_id' => $this->value($product, $key)->id,
            'value' => 'Aluminium,black', 'to' => 'Aluminium, black'];

        $given = $this->corrections(['values' => [[...$line('heat_spreader'), ...$same]]], apply: true);

        $this->assertSame([], $given['skipped']);
        $this->assertSame(['Aluminium, black', $same], [$this->value($product, 'heat_spreader')->value, $this->value($product, 'heat_spreader')->translations]);
        $this->assertSame([], $given['queued']);
        Queue::assertNothingPushed();

        $silent = $this->corrections(['values' => [$line('finish_note')]], apply: true);

        $this->assertNull($this->value($product, 'finish_note')->translations);
        $this->assertSame([$product->id], $silent['queued']);
        // The same on any writer: translations named with the text stay, a save after that names none.
        $value = $this->value($product, 'heat_spreader');
        $value->update(['value' => 'Aluminium (black)', 'translations' => $same]);
        $this->assertSame($same, $value->fresh()->translations);
        $value->update(['value' => 'Copper']);
        $this->assertNull($value->fresh()->translations);
        // A bare number is read with its unit: with another unit the old translation says another thing.
        $value->update(['value' => '450', 'unit' => 'W', 'translations' => ['uk' => '450 Вт']]);
        $this->corrections(['values' => [['do' => 'write', 'product' => $product->id, 'key' => 'heat_spreader', 'value_id' => $value->id, 'value' => '450', 'to' => '450', 'unit' => 'kW']]], apply: true);
        $this->assertSame(['kW', null], [$value->fresh()->unit, $value->fresh()->translations]);
    }

    public function test_the_admins_form_carries_the_old_translations_along_and_does_not_give_them_for_a_new_text(): void
    {
        $value = $this->value($this->product('ram', ['heat_spreader' => 'Aluminium']), 'heat_spreader');
        $value->update(['translations' => ['cs' => 'Hliník']]);
        $save = fn (string $text, array $translations): ?array => tap($value->fresh(), fn (AttributeValue $row) => $row->fill(app(ManualProductAttributes::class)
            ->normalize(['attribute_definition_id' => $row->attribute_definition_id, 'value' => $text, 'unit' => null, 'translations' => $translations], $row))->save())->fresh()->translations;

        $this->assertSame(['cs' => 'Hliník'], $save('Aluminium', ['cs' => 'Hliník']));
        $this->assertSame(['cs' => 'Měď'], $save('Copper', ['cs' => 'Měď']));
        $this->assertNull($save('Steel', ['cs' => 'Měď']));
    }

    public function test_a_value_is_not_moved_or_added_where_the_product_already_has_one(): void
    {
        $module = $this->product('ram', ['module_type' => '1Rx8', 'memory_rank' => 'Single rank']);
        $other = $this->product('ram', ['module_type' => 'RDIMM']);
        AttributeValue::query()->create(['attribute_definition_id' => $this->definition('memory_rank')->id,
            'product_variant_id' => $other->variants()->sole()->id, 'value' => 'Dual rank']);
        $plan = ['values' => [
            ['id' => 'move', 'value_id' => $this->value($module, 'module_type')->id, 'product' => $module->id, 'key' => 'module_type', 'value' => '1Rx8',
                'do' => 'move', 'into' => 'memory_rank', 'to' => 'Single rank, x8 (1Rx8)'],
            ['id' => 'level', 'value_id' => $this->value($other, 'module_type')->id, 'product' => $other->id, 'key' => 'module_type', 'value' => 'RDIMM',
                'do' => 'move', 'into' => 'memory_rank'],
            ['id' => 'add', 'product' => $module->id, 'do' => 'add', 'key' => 'memory_rank', 'to' => 'Single rank'],
            ['id' => 'nowhere', 'value_id' => $this->value($module, 'module_type')->id, 'product' => $module->id, 'key' => 'module_type', 'value' => '1Rx8',
                'do' => 'move', 'into' => 'rank_of_memory'],
        ]];

        $result = $this->corrections($plan, apply: true);

        $skipped = array_column($result['skipped'], 'text', 'line');
        $this->assertSame('у товара #'.$module->id.' уже есть «memory_rank»: «Single rank»', $skipped['move']);
        // A configuration's value counts too: the product already says it.
        $this->assertSame('у товара #'.$other->id.' уже есть «memory_rank»: «Dual rank»', $skipped['level']);
        $this->assertSame('у товара #'.$module->id.' уже есть «memory_rank»: «Single rank»', $skipped['add']);
        $this->assertSame('нет характеристики «rank_of_memory»', $skipped['nowhere']);
        $this->assertSame('1Rx8', $this->value($module, 'module_type')->value);
    }

    public function test_a_join_goes_into_and_out_of_a_yes_no_answer_by_the_keepers_rules(): void
    {
        $this->definition('ecc_memory', ['label' => 'ECC memory support', 'is_filterable' => false]);
        $this->definition('xmp_support', ['label' => 'XMP']);
        $this->definition('buffered', ['label' => 'Buffered']);
        $this->definition('overclocking', ['label' => 'Overclocking']);
        $plain = $this->product('ram', ['ecc_memory' => 'Non-ECC', 'xmp_support' => 'XMP 3.0', 'buffered' => 'No (unbuffered)', 'overclocking' => 'Yes, requires motherboard support']);
        $this->value($plain, 'xmp_support')->update(['translations' => ['cs' => 'XMP 3.0', 'uk' => 'XMP 3.0']]);
        $answers = $this->product('ram', ['ecc_memory' => 'No', 'xmp_support' => 'Yes', 'buffered' => 'Unbuffered', 'overclocking' => 'Supported']);
        $plan = ['joins' => [
            // Words that only repeat the answer go with "note": false; others stay as the note.
            ['id' => 'bare', 'category' => 'ram', 'key' => 'ecc_memory', 'from' => 'Non-ECC', 'to' => 'No', 'note' => false],
            ['id' => 'noted', 'category' => 'ram', 'key' => 'xmp_support', 'from' => 'XMP 3.0', 'to' => 'Yes'],
            // Out of an answer goes only what repeats the value it goes to.
            ['id' => 'out', 'category' => 'ram', 'key' => 'buffered', 'from' => 'No (unbuffered)', 'to' => 'Unbuffered'],
            ['id' => 'kept', 'category' => 'ram', 'key' => 'overclocking', 'from' => 'Yes, requires motherboard support', 'to' => 'Supported'],
            ['id' => 'answers', 'category' => 'ram', 'key' => 'xmp_support', 'from' => 'Yes', 'to' => 'No'],
        ]];

        $result = $this->corrections($plan, apply: true);

        $ecc = $this->value($plain, 'ecc_memory');
        $this->assertSame(['No', 'no', false, ['cs' => 'Ne', 'uk' => 'Ні', 'ru' => 'Нет']], [$ecc->value, $ecc->normalized_value, $ecc->boolean_value, $ecc->translations]);
        $xmp = $this->value($plain, 'xmp_support');
        $this->assertSame(['Yes (XMP 3.0)', 'yes', ['cs' => 'Ano (XMP 3.0)', 'uk' => 'Так (XMP 3.0)']], [$xmp->value, $xmp->normalized_value, $xmp->translations]);
        $this->assertSame('Unbuffered', $this->value($plain, 'buffered')->value);
        $this->assertSame('Yes, requires motherboard support', $this->value($plain, 'overclocking')->value);
        $this->assertContains('Оперативная память · ECC memory support: «Non-ECC» → «No» (1)', $this->said($result));
        $this->assertContains('Оперативная память · XMP: «XMP 3.0» → «Yes (XMP 3.0)» (1)', $this->said($result));
        $skipped = array_column($result['skipped'], 'text', 'line');
        $this->assertSame('пометка «requires motherboard support» потерялась бы: из ответа уходит только значение, которое повторяет то, куда идёт', $skipped['kept']);
        $this->assertStringStartsWith('обе стороны — ответы «Да»/«Нет»', $skipped['answers']);
        $this->assertSame('Yes', $this->value($answers, 'xmp_support')->value);
    }

    public function test_a_join_that_renames_writes_a_spelling_nobody_wrote_yet_with_its_translations(): void
    {
        $drives = [$this->product('ssd', ['interface' => 'NVMe, PCIe 4.0 x2']), $this->product('ssd', ['interface' => 'NVMe, PCIe 4.0 x2'])];
        $laptop = $this->product('laptops', ['interface' => 'NVMe, PCIe 4.0 x2']);
        $plan = ['joins' => [['id' => 'rename', 'category' => 'ssd', 'key' => 'interface', 'from' => 'NVMe, PCIe 4.0 x2', 'to' => 'PCIe 4.0 x2',
            'rename' => true, 'cs' => 'PCIe 4.0 x2 (cs)', 'uk' => 'PCIe 4.0 x2 (uk)'],
            ['id' => 'not-yet', 'category' => 'ssd', 'key' => 'interface', 'from' => 'PCIe 4.0 x2', 'to' => 'PCIe 4.0 ×2']]];

        $result = $this->corrections($plan, apply: true);

        foreach ($drives as $drive) {
            $this->assertSame(['PCIe 4.0 x2', ['cs' => 'PCIe 4.0 x2 (cs)', 'uk' => 'PCIe 4.0 x2 (uk)']],
                [$this->value($drive, 'interface')->value, $this->value($drive, 'interface')->translations]);
        }
        // Another category's shelf is its own.
        $this->assertSame('NVMe, PCIe 4.0 x2', $this->value($laptop, 'interface')->value);
        $this->assertContains('SSD-накопители · Интерфейс: «NVMe, PCIe 4.0 x2» → «PCIe 4.0 x2» (2)', $this->said($result));
        // Without "rename" the spelling joined into must exist.
        $this->assertSame([['list' => 'joins', 'line' => 'not-yet', 'text' => 'в категории нет значения «PCIe 4.0 ×2»']], $result['skipped']);
    }

    public function test_a_join_takes_the_spelling_typed_fields_and_translations_of_the_target_and_fills_only_missing_languages(): void
    {
        $this->definition('max_memory', ['data_type' => 'number', 'default_unit' => 'GB', 'is_filterable' => false]);
        $target = $this->product('cpu', ['max_memory' => '192 GB']);
        $this->value($target, 'max_memory')->update(['numeric_value' => 192, 'translations' => ['cs' => '192 GB']]);
        $source = $this->product('cpu', ['max_memory' => '192GB']);
        $plan = ['joins' => [['id' => 'join', 'category' => 'cpu', 'key' => 'max_memory', 'from' => '192GB', 'to' => '192 GB', 'cs' => 'jiný', 'uk' => '192 ГБ']]];

        $this->corrections($plan, apply: true);

        $joined = $this->value($source, 'max_memory');
        // A characteristic that is no filter is joined too.
        $this->assertSame(['192 GB', '192.0000', ['cs' => '192 GB', 'uk' => '192 ГБ']], [$joined->value, $joined->numeric_value, $joined->translations]);
    }

    public function test_a_merge_moves_the_values_and_drops_those_of_a_product_that_carries_both(): void
    {
        $this->definition('max_memory');
        $this->definition('maximum_memory', ['data_type' => 'number', 'default_unit' => 'GB']);
        $one = $this->product('cpu', ['max_memory' => '128'], ['card_attribute_keys' => ['max_memory']]);
        $this->value($one, 'max_memory')->update(['unit' => 'GB']);
        $both = $this->product('cpu', ['max_memory' => '256 GB', 'maximum_memory' => '192 GB']);
        $plan = ['merges' => [['id' => 'merge', 'from_key' => 'max_memory', 'into_key' => 'maximum_memory'],
            ['id' => 'built-in', 'from_key' => 'ram', 'into_key' => 'maximum_memory']]];

        $result = $this->corrections($plan, apply: true);

        $this->assertSame(['max_memory → maximum_memory: перенесено значений 1, отброшено 1 (у товара были обе)'], $this->said($result));
        // The moved value is read by the characteristic it went to.
        $moved = $this->value($one, 'maximum_memory');
        $this->assertSame(['128', 'GB', '128.0000'], [$moved->value, $moved->unit, $moved->numeric_value]);
        $this->assertSame('192 GB', $this->value($both, 'maximum_memory')->value);
        $this->assertSame(['maximum_memory'], $one->fresh()->card_attribute_keys);
        // The dictionary would merge a key the code relies on the other way round: that is not what the line says.
        $this->assertSame('«ram» встроенная: на неё опирается код, и объединение пошло бы в обратную сторону', $result['skipped'][0]['text']);
        $this->assertNotNull(AttributeDefinition::query()->where('key', 'ram')->first());
    }

    public function test_a_characteristic_changes_only_in_the_fields_given_and_a_name_given_is_kept(): void
    {
        $group = AttributeGroup::query()->create(['name' => 'Processor']);
        $turbo = $this->definition('max_turbo_frequency', ['label' => 'Max turbo frequency', 'is_filterable' => true,
            'translations' => ['en' => 'Max turbo frequency', 'cs' => 'Max. turbo frekvence']]);
        $processor = $this->product('cpu', ['max_turbo_frequency' => '5.6 GHz']);
        $unused = $this->definition('turbo_boost_note', ['is_filterable' => false]);
        $used = $this->definition('core_voltage');
        $this->product('cpu', ['core_voltage' => '1.2 V']);
        $formed = $this->definition('socket_note');
        DB::table('attribute_definition_category')->insert(['attribute_definition_id' => $unused->id, 'category_id' => $this->category('cpu')->id,
            'is_default' => false, 'is_required' => false, 'sort_order' => 9]);
        $this->example('cpu', 'socket_note', null, add: true);
        $plan = ['characteristics' => [
            ['id' => 'type', 'key' => 'max_turbo_frequency', 'type' => 'number', 'unit' => 'GHz', 'group' => 'Processor', 'en' => 'Maximum turbo frequency',
                'cs' => 'Maximální turbo frekvence', 'ru' => 'Турбочастота', 'de' => 'ignored'],
            ['id' => 'czech', 'key' => 'max_turbo_frequency', 'uk' => 'Турбочастота процесора', 'cs' => 'Турбо'],
            ['id' => 'answers', 'key' => 'core_voltage', 'type' => 'boolean'],
            ['id' => 'trace', 'key' => 'turbo_boost_note', 'do' => 'delete'],
            ['id' => 'values', 'key' => 'core_voltage', 'do' => 'delete'],
            ['id' => 'form', 'key' => 'socket_note', 'do' => 'delete'],
            ['id' => 'built-in', 'key' => 'socket', 'do' => 'delete'],
        ]];

        $result = $this->corrections($plan, apply: true);

        $turbo->refresh();
        $this->assertSame(['number', 'GHz', $group->id, true, 'Max turbo frequency'], [$turbo->data_type, $turbo->default_unit, $turbo->attribute_group_id,
            $turbo->is_filterable, $turbo->label]);
        $this->assertEquals(['en' => 'Maximum turbo frequency', 'cs' => 'Maximální turbo frekvence', 'ru' => 'Турбочастота'], $turbo->translations);
        // Another type re-reads the values: the number is found now.
        $this->assertSame('5.6000', $this->value($processor, 'max_turbo_frequency')->numeric_value);
        $this->assertContains('max_turbo_frequency: группа — Processor; тип — number; единица — GHz; названия: en «Maximum turbo frequency», cs «Maximální turbo frekvence», ru «Турбочастота»; значения прочитаны заново: 1, числом — 1',
            $this->said($result));
        // A name given by a person is not replaced by the keeper of names: it asks only for the language the line did not give.
        $this->assertSame(['uk'], app(CatalogNames::class)->missing()['definition.'.$turbo->id]['locales'] ?? null);
        $skipped = array_column($result['skipped'], 'text', 'line');
        $this->assertSame('название на cs «Турбо» не годится', $skipped['czech']);
        // «1.2 V» is no answer: as a yes/no characteristic it would stay a text nobody can tick.
        $this->assertSame('у «core_voltage» есть значения, которые не «да» и не «нет»', $skipped['answers']);
        // A row of a category with neither mark is a trace, not a use.
        $this->assertNull($unused->fresh());
        $this->assertSame('у «core_voltage» ещё 1 значений', $skipped['values']);
        $this->assertSame('«socket_note» стоит в форме: cpu', $skipped['form']);
        $this->assertSame('«socket» встроенная: обновление создало бы её снова', $skipped['built-in']);
        $this->assertNotNull($used->fresh());
        $this->assertNotNull($formed->fresh());
    }

    public function test_one_translation_is_given_to_every_row_with_exactly_that_text(): void
    {
        $rows = [$this->product('cpu', ['base_power' => '65 W processor base power']), $this->product('components', ['base_power' => '65 W processor base power'])];
        $this->value($rows[0], 'base_power')->update(['translations' => ['cs' => '65 W základní']]);
        $other = $this->product('cpu', ['base_power' => '65 W processor base power (PBP)']);
        $plan = ['translations' => [
            ['id' => 'one', 'key' => 'base_power', 'value' => '65 W processor base power', 'cs' => '65 W (základní příkon procesoru)', 'uk' => '65 W (базова потужність процесора)'],
            // Russian is no Ukrainian: checked as the translator's answer is.
            ['id' => 'russian', 'key' => 'base_power', 'value' => '65 W processor base power', 'uk' => '65 Вт (базовый режим)'],
            ['id' => 'none', 'key' => 'base_power', 'value' => '65 W', 'cs' => '65 W', 'uk' => '65 Вт'],
        ]];

        $result = $this->corrections($plan, apply: true);

        foreach ($rows as $row) {
            $this->assertSame(['cs' => '65 W (základní příkon procesoru)', 'uk' => '65 W (базова потужність процесора)'], $this->value($row, 'base_power')->translations);
        }
        $this->assertNull($this->value($other, 'base_power')->translations);
        $this->assertSame(['base_power · «65 W processor base power»: cs «65 W (základní příkon procesoru)», uk «65 W (базова потужність процесора)» (2)'], $this->said($result));
        $skipped = array_column($result['skipped'], 'text', 'line');
        $this->assertSame('перевод на uk «65 Вт (базовый режим)» не годится как перевод', $skipped['russian']);
        $this->assertSame('нет значений «65 W» у «base_power»', $skipped['none']);
    }

    public function test_an_example_is_rewritten_or_cleared_and_a_form_loses_and_gains_a_characteristic_while_values_stay(): void
    {
        $this->example('ram', 'data_rate', 'DDR4-3200 MHz');
        $module = $this->product('ram', ['module_type' => 'SO-DIMM']);
        $this->definition('module_count');
        $plan = [
            'examples' => [['id' => 'example', 'category' => 'ram', 'key' => 'data_rate', 'from' => 'DDR4-3200 MHz', 'to' => '3200 MT/s'],
                ['id' => 'clear', 'category' => 'ram', 'key' => 'memory_type', 'from' => null, 'to' => null]],
            'form' => [
                ['id' => 'remove', 'category' => 'ram', 'key' => 'module_type', 'do' => 'remove'],
                ['id' => 'add', 'category' => 'ram', 'key' => 'module_count', 'do' => 'add', 'after' => 'ram', 'example' => '2', 'section' => null, 'required' => false],
                ['id' => 'end', 'category' => 'ram', 'key' => 'heat_spreader', 'do' => 'add', 'section' => 'extra', 'required' => true],
                ['id' => 'after-gone', 'category' => 'ram', 'key' => 'buffered', 'do' => 'add', 'after' => 'module_type'],
                ['id' => 'inherited', 'category' => 'ram-kits', 'key' => 'buffered', 'do' => 'add'],
            ],
        ];
        $this->definition('heat_spreader');
        $this->definition('buffered');
        Category::query()->create(['name' => 'Комплекты', 'slug' => 'ram-kits', 'parent_id' => $this->category('ram')->id, 'product_type_affinity' => 'component']);

        $result = $this->corrections($plan, apply: true);

        $rows = collect(app(CategoryStandard::class)->formRows($this->category('ram')))->keyBy('attribute_definition_id');
        $this->assertSame('3200 MT/s', $rows[$this->definition('data_rate')->id]['example']);
        $this->assertSame(['mpn', 'ram', 'module_count', 'memory_type', 'data_rate', 'heat_spreader'], $this->formKeys('ram'));
        $this->assertSame(['2', false, CategoryStandard::MAIN], [$rows[$this->definition('module_count')->id]['example'],
            $rows[$this->definition('module_count')->id]['is_required'], $rows[$this->definition('module_count')->id]['section']]);
        $this->assertSame([true, CategoryStandard::EXTRA], [$rows[$this->definition('heat_spreader')->id]['is_required'], $rows[$this->definition('heat_spreader')->id]['section']]);
        // The values of the products stay.
        $this->assertSame('SO-DIMM', $this->value($module, 'module_type')->value);
        $skipped = array_column($result['skipped'], 'text', 'line');
        $this->assertSame('пример уже «»', $skipped['clear']);
        $this->assertSame('«module_type» не в форме «ram»: не после чего ставить', $skipped['after-gone']);
        $this->assertSame('у «ram-kits» нет своей формы, она берёт форму «ram»: одна строка стала бы всей её формой', $skipped['inherited']);
    }

    public function test_a_category_is_moved_renamed_and_readdressed_and_deleted_only_when_empty(): void
    {
        $components = $this->category('components');
        $shelf = Category::query()->create(['name' => 'Мониторы', 'slug' => 'monitors-2', 'parent_id' => $components->id, 'product_type_affinity' => 'other']);
        $kind = Category::query()->create(['name' => 'Игровые', 'slug' => 'gaming-monitors', 'parent_id' => $shelf->id, 'product_type_affinity' => 'other']);
        $full = Category::query()->create(['name' => 'Проекторы', 'slug' => 'projectors', 'product_type_affinity' => 'other']);
        $this->product('components', [], ['category_id' => $full->id]);
        $draft = $this->draft('monitors-2');
        $plan = ['categories' => [
            ['id' => 'move', 'slug' => 'monitors-2', 'parent' => 'other-tech', 'name' => 'Мониторы и экраны', 'en' => 'Monitors', 'cs' => 'Monitory', 'uk' => 'Монітори'],
            ['id' => 'own-kind', 'slug' => 'monitors-2', 'parent' => 'gaming-monitors'],
            ['id' => 'bad-name', 'slug' => 'monitors-2', 'cs' => 'Мониторы'],
            ['id' => 'readdress', 'slug' => 'monitors-2', 'new_slug' => 'monitors'],
            ['id' => 'taken', 'slug' => 'projectors', 'new_slug' => 'monitors'],
            ['id' => 'not-empty', 'slug' => 'projectors', 'do' => 'delete'],
            ['id' => 'kinds', 'slug' => 'monitors', 'do' => 'delete'],
            ['id' => 'starter', 'slug' => 'ram', 'new_slug' => 'memory'],
            ['id' => 'starter-kind', 'slug' => 'smart-watches', 'do' => 'delete'],
            ['id' => 'empty', 'slug' => 'gaming-monitors', 'do' => 'delete'],
        ]];

        $result = $this->corrections($plan, apply: true);

        $shelf->refresh();
        $this->assertSame(['monitors', 'other-tech', 'Мониторы и экраны'], [$shelf->slug, $shelf->parent->slug, $shelf->name]);
        $this->assertSame(['cs' => 'Monitory', 'en' => 'Monitors', 'uk' => 'Монітори'], $shelf->translations->pluck('name', 'locale')->all());
        // A draft names its category by the address: it follows the new one.
        $this->assertSame('monitors', $draft->fresh()->category);
        $this->assertNull($kind->fresh());
        $this->assertNotNull($full->fresh());
        $this->assertContains('Категория «monitors-2»: адрес «monitors-2» → «monitors» (черновиков: 1)', $this->said($result));
        $skipped = array_column($result['skipped'], 'text', 'line');
        $this->assertSame('«monitors-2» не может стоять под «gaming-monitors»: это она сама или её вид', $skipped['own-kind']);
        $this->assertSame('название на cs «Мониторы» не годится', $skipped['bad-name']);
        $this->assertSame('адрес «monitors» занят', $skipped['taken']);
        $this->assertSame('«projectors» не пуста: товаров 1, видов под ней 0', $skipped['not-empty']);
        $this->assertSame('«monitors» не пуста: товаров 0, видов под ней 1', $skipped['kinds']);
        $this->assertSame('«ram» — стартовая категория: обновление создало бы её снова под старым адресом', $skipped['starter']);
        $this->assertSame('«smart-watches» — стартовая категория: обновление создало бы её снова', $skipped['starter-kind']);
    }

    public function test_a_product_moves_to_another_shelf_and_takes_its_kind_of_goods(): void
    {
        $screen = Category::query()->create(['name' => 'Мониторы', 'slug' => 'monitors', 'product_type_affinity' => 'other']);
        $monitor = $this->product('components', ['display' => '27 in IPS']);
        $plan = ['places' => [['id' => 'place', 'product' => $monitor->id, 'from' => 'components', 'to' => 'monitors'],
            ['id' => 'nowhere', 'product' => $monitor->id, 'from' => 'monitors', 'to' => 'tablets']]];

        $result = $this->corrections($plan, apply: true);

        $this->assertSame([$screen->id, 'other'], [$monitor->fresh()->category_id, $monitor->fresh()->product_type]);
        $this->assertSame('27 in IPS', $this->value($monitor, 'display')->value);
        $this->assertSame('нет категории «tablets»', $result['skipped'][0]['text']);
    }

    public function test_a_text_is_corrected_in_one_language_and_in_three_and_a_piece_that_stands_twice_or_is_gone_is_skipped(): void
    {
        $product = $this->product('laptops', [], [
            'title' => 'MSI Vector 17 HX AI A2XWJG-009FR, Cosmos', 'model' => 'A2XWJG-009FR, Cosmos',
            'description' => 'A fast laptop. This listing describes a new, sealed product. Its documented two-socket scalability.',
            'translations' => ['cs' => ['title' => 'MSI Vector 17 HX AI A2XWJG-009FR, Cosmos', 'description' => 'Rychlý notebook. Tato nabídka popisuje nový produkt.'],
                'uk' => ['title' => 'MSI Vector 17 HX AI A2XWJG-009FR, Cosmos', 'description' => 'Швидкий ноутбук. Ця пропозиція описує новий товар.']],
        ], ['translations' => ['cs' => ['description' => 'Rychlý notebook. Tato nabídka popisuje nový produkt.']]]);
        $slug = $product->slug;
        $plan = ['texts' => [
            ['id' => 'en', 'product' => $product->id, 'field' => 'description', 'language' => 'en', 'find' => ' This listing describes a new, sealed product.', 'to' => ''],
            ['id' => 'cs', 'product' => $product->id, 'field' => 'description', 'language' => 'cs', 'find' => ' Tato nabídka popisuje nový produkt.', 'to' => ''],
            ['id' => 'uk', 'product' => $product->id, 'field' => 'description', 'language' => 'uk', 'find' => ' Ця пропозиція описує новий товар.', 'to' => ''],
            ['id' => 'title', 'product' => $product->id, 'field' => 'title', 'language' => 'en', 'find' => ', Cosmos', 'to' => ' Cosmos Edition'],
            ['id' => 'twice', 'product' => $product->id, 'field' => 'title', 'language' => 'cs', 'find' => 'A', 'to' => 'B'],
            ['id' => 'model', 'product' => $product->id, 'field' => 'model', 'find' => ', Cosmos', 'to' => ''],
            ['id' => 'model-language', 'product' => $product->id, 'field' => 'model', 'language' => 'cs', 'find' => 'A', 'to' => 'B'],
            ['id' => 'whole', 'product' => $product->id, 'field' => 'description', 'language' => 'en', 'whole' => true, 'was' => 'A fast laptop.',
                'to' => 'A fast laptop with two sockets.'],
            ['id' => 'whole-stale', 'product' => $product->id, 'field' => 'title', 'language' => 'uk', 'whole' => true, 'was' => 'Lenovo', 'to' => 'Lenovo'],
            ['id' => 'keeps', 'product' => $product->id, 'field' => 'title', 'language' => 'en', 'find' => 'Vector 17', 'to' => 'Vector 17 (2025)'],
            ['id' => 'empty-title', 'product' => $product->id, 'field' => 'title', 'language' => 'uk', 'whole' => true,
                'was' => 'MSI', 'to' => ' '],
        ]];

        $result = $this->corrections($plan, apply: true);

        $product->refresh();
        $this->assertSame('A fast laptop with two sockets.', $product->description);
        $this->assertSame('MSI Vector 17 (2025) HX AI A2XWJG-009FR Cosmos Edition', $product->title);
        $this->assertSame('A2XWJG-009FR', $product->model);
        // The other languages are not marked as lacking: the list brings them itself.
        $this->assertSame('Rychlý notebook.', $product->translations['cs']['description']);
        $this->assertSame('Швидкий ноутбук.', $product->translations['uk']['description']);
        $this->assertSame('MSI Vector 17 HX AI A2XWJG-009FR, Cosmos', $product->translations['cs']['title']);
        // A configuration's copy of the text follows its product's.
        $this->assertSame('Rychlý notebook.', $product->variants()->sole()->translations['cs']['description']);
        // The address of the product does not change.
        $this->assertSame($slug, $product->slug);
        $skipped = array_column($result['skipped'], 'text', 'line');
        $this->assertSame('«A» стоит в тексте 2 раза', $skipped['twice']);
        $this->assertSame('у модели нет языков', $skipped['model-language']);
        $this->assertSame('текст начинается не с «Lenovo»: «MSI Vector 17 HX AI A2XWJG-009FR, Cosmos…»', $skipped['whole-stale']);
        $this->assertSame('название не может стать пустым', $skipped['empty-title']);

        $again = $this->corrections($plan, apply: true);

        $this->assertSame([], $again['done']);
        $this->assertSame('MSI Vector 17 (2025) HX AI A2XWJG-009FR Cosmos Edition', $product->fresh()->title);
        $skipped = array_column($again['skipped'], 'text', 'line');
        $this->assertSame('в тексте уже стоит «Vector 17 (2025)»', $skipped['keeps']);
        $this->assertSame('текст уже такой', $skipped['whole']);
    }

    public function test_the_command_reads_the_file_and_prints_the_list_the_skipped_the_left_out_and_the_totals(): void
    {
        [$plan] = $this->everyKind();
        $plan['values'][0]['verdict'] = 'rejected';
        $plan['places'][0]['from'] = 'laptops';
        $plan['notes'] = ['a reader wrote this'];

        [$code, $output] = $this->command($plan);

        $this->assertSame(0, $code);
        $this->assertStringContainsString("Значения (4)\n  Товар", $output);
        $this->assertStringContainsString('Пропущено (1)', $output);
        $this->assertStringContainsString('  place · Места товаров: товар #', $output);
        $this->assertStringContainsString("Отложено решением рецензента (1)\n  write · Значения: решение «rejected»", $output);
        $this->assertStringContainsString('Неизвестные списки не читались: notes.', $output);
        $this->assertStringContainsString('Выполнилось бы: 16; пропущено: 1; отложено решением: 1.', $output);
        $lines = array_values(array_filter(explode("\n", trim($output))));
        $this->assertStringStartsWith('Ничего не записано: это показ. Записать — php artisan catalog:corrections ', end($lines));
        $this->assertStringEndsWith(' --apply', end($lines));

        $missing = Artisan::call('catalog:corrections', ['file' => storage_path('framework/testing/no-such-list.json')]);
        $this->assertSame([1, 'Нет файла '.storage_path('framework/testing/no-such-list.json').'.'], [$missing, trim(Artisan::output())]);
        $this->assertSame(1, $this->command('[{"values": []}]', raw: true)[0]);
        $this->assertStringContainsString('Файл не читается как JSON', $this->command('{"values": [', raw: true)[1]);
    }

    /**
     * A catalog with a line of every kind that applies to it.
     *
     * @return array{0: array<string, list<array<string, mixed>>>, 1: Product, 2: Product, 3: Product}
     */
    private function everyKind(): array
    {
        $wd = Brand::query()->create(['name' => 'WD', 'slug' => 'wd']);
        Brand::query()->create(['name' => 'Western Digital', 'slug' => 'western-digital']);
        AttributeGroup::query()->create(['name' => 'Memory']);
        $this->definition('buffered', ['label' => 'Buffered']);
        $this->definition('memory_timings');
        $this->definition('heat_spreader');
        $this->definition('module_count');
        $first = $this->product('ram', ['buffered' => 'Unbuffered', 'data_rate' => 'DDR4-3200', 'memory_size' => '16 GB', 'xmp_support' => 'Yes, XMP 3.0',
            'warranty_note' => 'Lifetime'], ['title' => 'Kingston module', 'description' => 'A module. This listing describes a new, sealed product.', 'brand_id' => $wd->id]);
        $second = $this->product('ram', ['buffered' => 'No (unbuffered)', 'ram' => '32 GB', 'memory_size' => '32 GB', 'heatsink' => 'Yes, aluminium']);
        $moved = $this->product('components', [], ['title' => 'Docking station']);
        Category::query()->create(['name' => 'Мониторы', 'slug' => 'monitors-2', 'parent_id' => $this->category('components')->id, 'product_type_affinity' => 'other']);
        Category::query()->create(['name' => 'Пустая полка', 'slug' => 'empty-shelf', 'product_type_affinity' => 'other']);
        $this->example('ram', 'data_rate', 'DDR4-3200 MHz');
        $value = fn (Product $product, string $key): int => $this->value($product, $key)->id;

        return [[
            'places' => [['id' => 'place', 'product' => $moved->id, 'from' => 'components', 'to' => 'other-tech']],
            'values' => [
                ['id' => 'write', 'value_id' => $value($first, 'data_rate'), 'product' => $first->id, 'key' => 'data_rate', 'value' => 'DDR4-3200', 'do' => 'write',
                    'to' => '3200 MT/s', 'reason' => 'The speed is written as the shops write it.'],
                ['id' => 'translate', 'value_id' => $value($first, 'xmp_support'), 'product' => $first->id, 'key' => 'xmp_support', 'value' => 'Yes, XMP 3.0',
                    'do' => 'translate', 'cs' => 'Ano, XMP 3.0', 'uk' => 'Так, XMP 3.0'],
                ['id' => 'move', 'value_id' => $value($second, 'heatsink'), 'product' => $second->id, 'key' => 'heatsink', 'value' => 'Yes, aluminium',
                    'do' => 'move', 'into' => 'heat_spreader'],
                ['id' => 'delete', 'value_id' => $value($first, 'warranty_note'), 'product' => $first->id, 'key' => 'warranty_note', 'value' => 'Lifetime', 'do' => 'delete'],
                ['id' => 'add', 'product' => $second->id, 'do' => 'add', 'key' => 'module_count', 'to' => '2'],
            ],
            'joins' => [['id' => 'join', 'category' => 'ram', 'key' => 'buffered', 'from' => 'No (unbuffered)', 'to' => 'Unbuffered', 'rows' => 1]],
            'merges' => [['id' => 'merge', 'from_key' => 'memory_size', 'into_key' => 'ram']],
            'characteristics' => [['id' => 'characteristic', 'key' => 'memory_timings', 'filterable' => false, 'group' => 'Memory', 'ru' => 'Тайминги']],
            'groups' => [['id' => 'group', 'name' => 'Memory', 'ru' => 'Память']],
            'translations' => [['id' => 'translation', 'key' => 'buffered', 'value' => 'Unbuffered', 'cs' => 'Nebufferovaná', 'uk' => 'Небуферизована']],
            'examples' => [['id' => 'example', 'category' => 'ram', 'key' => 'data_rate', 'from' => 'DDR4-3200 MHz', 'to' => '3200 MT/s']],
            'form' => [['id' => 'remove', 'category' => 'ram', 'key' => 'module_type', 'do' => 'remove'],
                ['id' => 'add-row', 'category' => 'ram', 'key' => 'module_count', 'do' => 'add', 'after' => 'ram']],
            'categories' => [['id' => 'category', 'slug' => 'monitors-2', 'parent' => 'other-tech', 'en' => 'Monitors'],
                ['id' => 'delete-category', 'slug' => 'empty-shelf', 'do' => 'delete']],
            'texts' => [['id' => 'text', 'product' => $first->id, 'field' => 'description', 'language' => 'en',
                'find' => ' This listing describes a new, sealed product.', 'to' => '']],
            'brands' => [['id' => 'brand', 'brand' => 'WD', 'into' => 'Western Digital']],
        ], $first, $second, $moved];
    }

    /** @return array{done: list<array<string, string>>, skipped: list<array<string, string>>, left_out: list<array<string, string>>} */
    private function corrections(array $plan, bool $apply = false): array
    {
        return app(CatalogCorrections::class)->run($plan, $apply);
    }

    /**
     * The command with the list in a file, as an operator runs it. Windows ends the lines of the console its own way.
     *
     * @return array{0: int, 1: string}
     */
    private function command(array|string $plan, bool $apply = false, bool $raw = false): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'corrections');
        file_put_contents($file, $raw ? (string) $plan : json_encode($plan, JSON_UNESCAPED_UNICODE));
        try {
            $code = Artisan::call('catalog:corrections', ['file' => $file, '--apply' => $apply]);

            return [$code, str_replace("\r\n", "\n", Artisan::output())];
        } finally {
            unlink($file);
        }
    }

    /** @return list<string> */
    private function said(array $result, string $part = 'done'): array
    {
        return array_column($result[$part], 'text');
    }

    /** What the catalog holds, to compare before and after. */
    private function snapshot(): array
    {
        $tables = ['products', 'product_variants', 'attribute_values', 'attribute_definitions', 'attribute_groups', 'attribute_definition_category',
            'categories', 'category_translations', 'brands', 'product_drafts'];

        return collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()
            ->map(fn (object $row): string => (string) json_encode($row, JSON_UNESCAPED_UNICODE))->sort()->values()->all()])->all();
    }

    /** @param  array<string, string>  $values  key => value of the product itself */
    private function product(string $category, array $values = [], array $fields = [], array $variant = []): Product
    {
        $number = ++$this->sequence;
        $product = Product::query()->create(['title' => 'Correction fixture '.$number, 'category_id' => $this->category($category)->id,
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now(), ...$fields]);
        $product->variants()->create(['condition' => 'new', 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock',
            'is_default' => true, 'is_active' => true, 'price' => 1000, ...$variant]);
        foreach ($values as $key => $value) {
            AttributeValue::query()->create(['attribute_definition_id' => $this->definition($key)->id, 'product_id' => $product->id, 'value' => $value]);
        }

        return $product->fresh();
    }

    private function definition(string $key, array $attributes = []): AttributeDefinition
    {
        $definition = AttributeDefinition::query()->firstOrCreate(['key' => $key], ['label' => ucfirst(str_replace('_', ' ', $key)),
            'data_type' => 'text', 'is_filterable' => true, 'is_variant' => false]);
        if ($attributes !== []) {
            $definition->update($attributes);
        }

        return $definition;
    }

    private function category(string $slug): Category
    {
        return Category::query()->where('slug', $slug)->firstOrFail();
    }

    /** The product's value of a characteristic, its own or a configuration's. */
    private function value(Product $product, string $key): ?AttributeValue
    {
        return AttributeValue::query()->where('attribute_definition_id', AttributeDefinition::query()->where('key', $key)->value('id'))
            ->where(fn ($query) => $query->where('product_id', $product->id)
                ->orWhereIn('product_variant_id', ProductVariant::query()->where('product_id', $product->id)->select('id')))->first();
    }

    /** Sets the example of a characteristic in a category's own form; with $add the characteristic joins the form first. */
    private function example(string $category, string $key, ?string $example, bool $add = false): void
    {
        $standard = app(CategoryStandard::class);
        $rows = $standard->formRows($this->category($category));
        if ($add) {
            $rows[] = ['attribute_definition_id' => $this->definition($key)->id, 'example' => null, 'is_required' => false, 'section' => CategoryStandard::MAIN];
        }
        foreach ($rows as $at => $row) {
            if ($row['attribute_definition_id'] === $this->definition($key)->id) {
                $rows[$at]['example'] = $example;
            }
        }
        $standard->syncForm($this->category($category), $rows);
    }

    /** @return list<string> */
    private function formKeys(string $category): array
    {
        return array_map(fn (array $row): string => (string) AttributeDefinition::query()->whereKey($row['attribute_definition_id'])->value('key'),
            app(CategoryStandard::class)->formRows($this->category($category)));
    }

    private function draft(string $category): ProductDraft
    {
        $number = ++$this->sequence;
        $update = TelegramUpdate::query()->create(['update_id' => 880000 + $number, 'telegram_user_id' => '42', 'chat_id' => '900',
            'message_id' => $number, 'text' => 'Correction fixture '.$number, 'payload' => [], 'status' => 'completed']);
        $run = AiRun::query()->create(['telegram_update_id' => $update->id, 'provider' => 'openai', 'model' => 'test-fixture',
            'status' => 'completed', 'prompt' => 'Correction fixture', 'started_at' => now(), 'completed_at' => now()]);

        return ProductDraft::query()->create(['telegram_update_id' => $update->id, 'ai_run_id' => $run->id, 'requested_by_telegram_user_id' => '42',
            'status' => 'pending_review', 'title' => 'Fixture monitor '.$number, 'product_type' => 'other', 'category' => $category,
            'specifications' => [], 'sources' => [], 'image_urls' => [], 'confidence' => 0.9]);
    }
}
