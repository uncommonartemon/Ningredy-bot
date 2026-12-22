<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\ManageCategoryStandard;
use App\Jobs\TranslateProductText;
use App\Models\AiOperation;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\TelegramUpdate;
use App\Services\Catalog\CategoryStandard;
use App\Services\Catalog\TitleComposer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

/**
 * Decision of 2026-12-22: what the buttons of a category's page do with its products, the chat does too - the report by
 * the form, the values written as the form writes them, the titles by the template. The page shows the change before its
 * button makes it; the chat shows it in one message and makes it in a later one, on the person's word.
 */
class CategoryStandardInTheChatTest extends TestCase
{
    use RefreshDatabase;

    private Category $ram;

    private int $updates = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['services.telegram.allowed_user_ids' => ['12345']]);
        $this->ram = Category::query()->where('slug', 'ram')->firstOrFail();
    }

    public function test_the_report_says_the_totals_first_and_then_what_each_product_lacks(): void
    {
        [$capacity, $module, $voltage] = $this->form();
        $full = $this->product('Full module', 'A-1');
        $bare = $this->product('Bare module', 'A-2');
        $odd = $this->product('Odd module', 'A-3');
        foreach ([[$full, $capacity, '16 GB'], [$full, $module, 'UDIMM'], [$full, $voltage, '1.2 V'], [$odd, $capacity, '8гб'], [$odd, $module, 'Unbuffered']] as [$product, $definition, $value]) {
            $this->value($product, $definition, $value);
        }

        $report = $this->ask(['action' => 'report', 'category' => 'ram']);

        $this->assertSame([true, 'ram', 'ram', 3, 1, 5, 9], [$report['ok'], $report['category'], $report['form_of'],
            $report['products'], $report['complete'], $report['filled'], $report['of']]);
        // Named in the language the chat's cards are read in, what is missing at most products first.
        $this->assertSame([['characteristic' => 'Напруга', 'products' => 2], ['characteristic' => 'Обʼєм', 'products' => 1], ['characteristic' => 'Тип модуля', 'products' => 1]],
            $report['missing']);
        $this->assertSame([1, 1], [$report['inexact'], $report['values_to_standardize']]);
        // The product that lacks most stands on top; the full one is only counted.
        $this->assertSame([[$bare->id, 0, ['Обʼєм', 'Тип модуля', 'Напруга'], null], [$odd->id, 2, ['Напруга'], ['Тип модуля «Unbuffered»']]],
            array_map(fn (array $row): array => [$row['product_id'], $row['filled'], $row['missing'], $row['inexact'] ?? null], $report['rows']));
        $this->assertSame(0, $report['more']);
        $this->assertStringContainsString('totals first', $report['next']);

        // A kind without a form is read by its parent's, and the answer says whose; with none anywhere there is nothing to compare.
        $this->ram->attributeDefinitions()->newPivotQuery()->update(['is_default' => false, 'is_required' => false]);
        $none = $this->ask(['action' => 'report', 'category' => 'ram']);
        $this->assertSame([false, false, 'no_form'], [$none['ok'], $none['written'], $none['problems'][0]['reason']]);
        app(CategoryStandard::class)->syncForm(Category::query()->where('slug', 'components')->firstOrFail(), [['attribute_definition_id' => $capacity->id, 'example' => '16 GB']]);
        $inherited = $this->ask(['action' => 'report', 'category' => 'ram']);
        $this->assertSame(['components', 3, 2], [$inherited['form_of'], $inherited['of'], $inherited['filled']]);
        $this->assertSame(0, AiOperation::query()->count());
    }

    public function test_a_preview_writes_nothing_says_what_to_call_next_and_is_not_applied_by_its_own_message(): void
    {
        [$capacity] = $this->form();
        $this->ram->update(['title_parts' => [['part' => 'brand'], ['part' => 'mpn']]]);
        $product = $this->product('Module typed by hand', 'KVR24N17S8/8', 'Kingston');
        $value = $this->value($product, $capacity, '8гб');

        foreach (['standardize' => ['8гб', '8 GB'], 'rename' => ['Module typed by hand', 'Kingston KVR24N17S8/8']] as $action => [$from, $to]) {
            $message = $this->message();
            $preview = $this->ask(['action' => $action, 'category' => 'ram'], $message);

            $this->assertSame([true, false, 1, 1, 0], [$preview['ok'], $preview['written'], $preview['changes'], $preview['products'], $preview['more']]);
            $this->assertSame([$product->id, $from, $to], [$preview['rows'][0]['product_id'], $preview['rows'][0]['from'], $preview['rows'][0]['to']]);
            $this->assertStringContainsString('mode=apply', $preview['next']);

            // The person has not answered yet: the message that shows a change cannot make it.
            $early = $this->ask(['action' => $action, 'category' => 'ram', 'mode' => 'apply'], $message);
            $this->assertSame([false, false, 'not_shown', [$product->id]], [$early['ok'], $early['written'], $early['problems'][0]['reason'], $early['problems'][0]['product_ids']]);
        }
        $this->assertSame(['8гб', 'Module typed by hand'], [$value->fresh()->value, $product->fresh()->title]);
        // A value names its product and its characteristic beside it.
        $row = $this->ask(['action' => 'standardize', 'category' => 'ram'])['rows'][0];
        $this->assertSame(['Module typed by hand', 'Обʼєм'], [$row['product'], $row['characteristic']]);
        Queue::assertNothingPushed();
        $this->assertSame(0, AiOperation::query()->where('status', 'completed')->count());
    }

    public function test_the_values_shown_are_written_on_the_persons_word_a_part_and_then_the_whole(): void
    {
        [$capacity, $module] = $this->form();
        $first = $this->product('First', 'A-1');
        $second = $this->product('Second', 'A-2');
        $values = [$this->value($first, $capacity, '8гб'), $this->value($first, $module, '260-pin SO DIMM'), $this->value($second, $capacity, '16гб')];
        $standard = $this->product('Third', 'A-3');
        $this->value($standard, $capacity, '32 GB');
        $this->assertSame(3, $this->ask(['action' => 'standardize', 'category' => 'ram'])['changes']);

        // The products named, and only they; one that needs nothing is said to be so.
        $word = $this->message();
        $part = $this->ask(['action' => 'standardize', 'category' => 'ram', 'mode' => 'apply', 'product_ids' => [$first->id, $standard->id]], $word);
        $this->assertSame([true, true, 2, 1, [$standard->id]], [$part['ok'], $part['written'], $part['changed'], $part['products'], $part['unchanged']]);
        $this->assertSame(['8 GB', 'SO-DIMM', '16гб'], array_map(fn (AttributeValue $value): string => $value->fresh()->value, $values));
        Queue::assertPushed(TranslateProductText::class, 1);
        Queue::assertPushed(TranslateProductText::class, fn (TranslateProductText $job): bool => $job->productId === $first->id);

        // The same message handled again answers with what it did, not with «nothing left».
        $again = $this->ask(['action' => 'standardize', 'category' => 'ram', 'mode' => 'apply', 'product_ids' => [$first->id, $standard->id]], $word);
        $this->assertSame($part, $again);

        $rest = $this->ask(['action' => 'standardize', 'category' => 'ram', 'mode' => 'apply']);
        // Written as an operator's value is: the row of the filter follows it.
        $this->assertSame([true, 1, '16 GB', '16 gb'], [$rest['written'], $rest['changed'], $values[2]->fresh()->value, $values[2]->fresh()->normalized_value]);
        $operation = AiOperation::query()->findOrFail($rest['operation_id']);
        $this->assertSame(['ManageCategoryStandard', 'standardize_values', 'completed', $this->ram->id],
            [$operation->tool, $operation->action, $operation->status, $operation->target_id]);

        // Nothing is left: the preview says so, and applying it changes nothing.
        $this->assertStringContainsString('nothing to apply', $this->ask(['action' => 'standardize', 'category' => 'ram'])['next']);
        $this->assertSame([true, false, 0], array_values(array_intersect_key($this->ask(['action' => 'standardize', 'category' => 'ram', 'mode' => 'apply']),
            ['ok' => true, 'written' => true, 'changed' => true])));
    }

    /** A title somebody typed is theirs until they saw what it becomes and agreed. */
    public function test_a_title_typed_by_hand_is_replaced_only_when_its_product_was_in_the_preview(): void
    {
        $this->ram->update(['title_parts' => [['part' => 'brand'], ['part' => 'mpn']]]);
        $shown = $this->product('Shown', 'KVR-1', 'Kingston');
        $shown->forceFill(['slug' => 'shown-module', 'translations' => ['cs' => ['title' => 'Starý název', 'description' => 'Popis']]])->save();
        $typed = $this->product('Typed before', 'KVR-2', 'Kingston');
        $this->assertSame(2, $this->ask(['action' => 'rename', 'category' => 'ram'])['changes']);

        // Between the preview and the person's word one title is typed anew and one product joins the category.
        $typed->update(['title' => 'Typed after the preview']);
        $added = $this->product('Added after the preview', 'KVR-3', 'Kingston');

        $whole = $this->ask(['action' => 'rename', 'category' => 'ram', 'mode' => 'apply']);
        $this->assertSame([true, 1, [['product_id' => $shown->id, 'from' => 'Shown', 'to' => 'Kingston KVR-1']]], [$whole['written'], $whole['changed'], $whole['rows']]);
        $this->assertSame([2, [['product_id' => $typed->id, 'reason' => 'changed_since_shown'], ['product_id' => $added->id, 'reason' => 'not_shown']]],
            [$whole['left']['products'], $whole['left']['rows']]);
        $shown->refresh();
        // The address stays, the translated title goes and is asked for again.
        $this->assertSame(['Kingston KVR-1', 'shown-module', ['description' => 'Popis']], [$shown->title, $shown->slug, $shown->translations['cs']]);
        $this->assertSame(['Typed after the preview', 'Added after the preview'], [$typed->fresh()->title, $added->fresh()->title]);
        Queue::assertPushed(TranslateProductText::class, 1);

        // Named one by one they are refused with the reason, and nothing of the message is written.
        foreach ([[$typed->id, 'changed_since_shown'], [$added->id, 'not_shown']] as [$id, $reason]) {
            $refused = $this->ask(['action' => 'rename', 'category' => 'ram', 'mode' => 'apply', 'product_ids' => [$id]]);
            $this->assertSame([false, $reason, [$id]], [$refused['ok'], $refused['problems'][0]['reason'], $refused['problems'][0]['product_ids']]);
        }
        $laptop = $this->product('A laptop', 'T14', 'Lenovo', Category::query()->where('slug', 'laptops')->firstOrFail());
        $strange = $this->ask(['action' => 'rename', 'category' => 'ram', 'mode' => 'apply', 'product_ids' => [$laptop->id, 999999]]);
        $this->assertSame(['not_in_category', [$laptop->id, 999999]], [$strange['problems'][0]['reason'], $strange['problems'][0]['product_ids']]);
        $this->assertSame(['Typed after the preview', 'Added after the preview', 'A laptop'], [$typed->fresh()->title, $added->fresh()->title, $laptop->fresh()->title]);

        // Shown and agreed to, they are renamed too; a preview read once more by the message that agrees takes no word back.
        $this->ask(['action' => 'rename', 'category' => 'ram']);
        $word = $this->message();
        $this->ask(['action' => 'rename', 'category' => 'ram'], $word);
        $this->assertSame(2, $this->ask(['action' => 'rename', 'category' => 'ram', 'mode' => 'apply'], $word)['changed']);
        $this->assertSame(['Kingston KVR-2', 'Kingston KVR-3'], [$typed->fresh()->title, $added->fresh()->title]);
    }

    public function test_one_products_title_is_built_by_the_template_of_its_own_category(): void
    {
        $product = $this->product('Old name', 'M378A1K43CB2-CTD', 'Samsung');
        $bare = $this->product('No code at all');

        // Neither the category nor its parent has a template yet: the answer says so instead of inventing a title.
        foreach ([['product_id' => $product->id], ['category' => 'ram']] as $about) {
            $this->assertSame('no_template', $this->ask(['action' => 'rename', ...$about])['problems'][0]['reason']);
        }
        $this->ram->update(['title_parts' => [['part' => 'brand'], ['part' => 'mpn']]]);

        $preview = $this->ask(['action' => 'rename', 'product_id' => $product->id]);
        $this->assertSame([[['product_id' => $product->id, 'from' => 'Old name', 'to' => 'Samsung M378A1K43CB2-CTD']], 'Old name'], [$preview['rows'], $product->fresh()->title]);
        $done = $this->ask(['action' => 'rename', 'product_id' => $product->id, 'mode' => 'apply']);
        $this->assertSame([true, 1, 'Samsung M378A1K43CB2-CTD'], [$done['written'], $done['changed'], $product->fresh()->title]);

        // Named so already there is nothing to do; without a brand, a model or a code there is nothing to build from.
        $this->assertSame([true, 0], [$this->ask(['action' => 'rename', 'product_id' => $product->id])['ok'], $this->ask(['action' => 'rename', 'product_id' => $product->id])['changes']]);
        $this->assertSame('nothing_to_build_from', $this->ask(['action' => 'rename', 'product_id' => $bare->id])['problems'][0]['reason']);
        $this->assertSame('product_not_found', $this->ask(['action' => 'rename', 'product_id' => 999999])['problems'][0]['reason']);

        // A product shown in its category's preview was seen: it can then be agreed to by itself.
        $other = $this->product('Another old name', 'M471A5244CB0', 'Samsung');
        $this->ask(['action' => 'rename', 'category' => 'ram']);
        $this->assertSame(1, $this->ask(['action' => 'rename', 'product_id' => $other->id, 'mode' => 'apply'])['changed']);
        $this->assertSame('Samsung M471A5244CB0', $other->fresh()->title);
    }

    public function test_more_changes_than_one_answer_lists_are_counted_and_listed_on_request_and_all_of_them_are_written(): void
    {
        $this->ram->update(['title_parts' => [['part' => 'brand'], ['part' => 'mpn']]]);
        $products = collect(range(1, 33))->map(fn (int $number): Product => $this->product("Module {$number}", "KVR-{$number}", 'Kingston'));

        $preview = $this->ask(['action' => 'rename', 'category' => 'ram']);
        $this->assertSame([33, 30, 3], [$preview['changes'], count($preview['rows']), $preview['more']]);
        $rest = $this->ask(['action' => 'rename', 'category' => 'ram', 'offset' => 30]);
        $this->assertSame([$products->slice(30)->pluck('id')->all(), 0], [array_column($rest['rows'], 'product_id'), $rest['more']]);

        $done = $this->ask(['action' => 'rename', 'category' => 'ram', 'mode' => 'apply']);
        $this->assertSame([33, 30, 3], [$done['changed'], count($done['rows']), $done['more']]);
        $this->assertSame('Kingston KVR-33', $products->last()->fresh()->title);
    }

    /** The admin's window lists three hundred renames; products named rightly must not take their places. */
    public function test_a_long_category_is_read_to_its_end_for_a_rename_and_for_the_report(): void
    {
        [$capacity] = $this->form();
        $this->ram->update(['title_parts' => [['part' => 'brand'], ['part' => 'mpn']]]);
        $this->product('Kingston KVR-1', 'KVR-1', 'Kingston');
        $second = $this->product('Second', 'KVR-2', 'Kingston');
        $third = $this->product('Third', 'KVR-3', 'Kingston');
        $this->value($third, $capacity, '16 GB');

        $composer = app(TitleComposer::class);
        $this->assertSame([$second->id], array_keys($composer->renames($this->ram, 1)));
        $this->assertSame([$second->id, $third->id], array_keys($composer->renames($this->ram, null)));
        $standard = app(CategoryStandard::class);
        $this->assertSame([[$third->id], 3], [array_column($standard->productReport($this->ram, 1), 'id'), count($standard->productReport($this->ram, null))]);
    }

    public function test_only_the_shops_people_ask_for_it_and_the_assistant_has_the_tool(): void
    {
        $stranger = $this->message('67890');
        $answer = $this->ask(['action' => 'report', 'category' => 'ram'], $stranger);
        $this->assertSame([false, false], [$answer['ok'], $answer['written']]);
        $this->assertArrayNotHasKey('rows', $answer);

        $agent = new ServerAssistantAgent($stranger);
        $this->assertContains(ManageCategoryStandard::class, collect($agent->tools())->map(fn (object $tool): string => $tool::class)->all());
        $words = preg_replace('/\s+/', ' ', (string) $agent->instructions());
        $this->assertStringContainsString('title template is ManageCategoryStandard: «чего не хватает у SSD»', $words);
        $this->assertStringContainsString('write nothing until the person agrees in a later message', $words);
    }

    /** @return list<AttributeDefinition> the memory's form: capacity, module type and voltage */
    private function form(): array
    {
        $definitions = [];
        foreach ([['ram', 'Обʼєм', '16 GB'], ['module_type', 'Тип модуля', 'UDIMM / RDIMM / SO-DIMM'], ['voltage', 'Напруга', '1.2 V']] as [$key, $name, $example]) {
            $definition = AttributeDefinition::query()->firstOrCreate(['key' => $key], ['label' => $key, 'data_type' => 'text']);
            $definition->update(['translations' => ['uk' => $name]]);
            $definitions[] = $definition;
            $rows[] = ['attribute_definition_id' => $definition->id, 'example' => $example, 'is_required' => true];
        }
        app(CategoryStandard::class)->syncForm($this->ram, $rows);

        return $definitions;
    }

    private function product(string $title, ?string $mpn = null, ?string $brand = null, ?Category $category = null): Product
    {
        $category ??= $this->ram;
        $product = Product::query()->create(['title' => $title, 'category_id' => $category->id, 'product_type' => $category->product_type_affinity ?? 'component',
            'status' => 'published', 'is_active' => true, 'brand_id' => $brand === null ? null : Brand::query()->firstOrCreate(['name' => $brand], ['is_active' => true])->id]);
        ProductVariant::query()->create(['product_id' => $product->id, 'mpn' => $mpn, 'is_default' => true, 'is_active' => true]);

        return $product;
    }

    private function value(Product $product, AttributeDefinition $definition, string $value): AttributeValue
    {
        return AttributeValue::query()->create(['attribute_definition_id' => $definition->id, 'product_id' => $product->id, 'value' => $value]);
    }

    /** @return array<string, mixed> the tool's answer to a message of its own, unless one is given */
    private function ask(array $input, ?TelegramUpdate $message = null): array
    {
        return json_decode((string) (new ManageCategoryStandard($message ?? $this->message()))->handle(new Request($input)), true, flags: JSON_THROW_ON_ERROR);
    }

    private function message(string $user = '12345'): TelegramUpdate
    {
        return TelegramUpdate::create(['update_id' => 980000 + (++$this->updates), 'chat_id' => '98765', 'telegram_user_id' => $user,
            'text' => '…', 'payload' => [], 'status' => 'processing']);
    }
}
