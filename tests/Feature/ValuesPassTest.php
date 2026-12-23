<?php

namespace Tests\Feature;

use App\Ai\Agents\AttributeValueKeeperAgent;
use App\Filament\Support\LocalizedName;
use App\Jobs\GoOverCategoryValues;
use App\Jobs\TranslateProductText;
use App\Models\AiOperation;
use App\Models\AiRun;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\TelegramUpdate;
use App\Services\Catalog\AttributeValueKeeper;
use App\Services\Catalog\ValuesPass;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * Decision of 2026-12-22: one spelling per value over the whole catalog, on request. A pass asks the model category by
 * category and only writes down what it would join; what was shown is joined on a separate word, without a model.
 */
class ValuesPassTest extends TestCase
{
    use RefreshDatabase;

    /** What the model says about the shelf of memory(). */
    private const array MEMORY = [['memory_type', 'DDR4 SDRAM', 'DDR4'], ['buffered', 'No', 'Unbuffered']];

    /** @var list<string> the categories the model was asked about */
    private array $asked = [];

    private int $worked = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_a_pass_goes_category_by_category_and_only_writes_down_what_it_would_join(): void
    {
        $this->memory();
        $this->shelf('ssd', 'bus', ['PCIe 4.0 x4', 'PCIe 4.0 x4', 'PCI Express 4.0 x4']);
        // One product of its kind has nothing to compare itself with: the category is gone over and nobody is asked.
        $this->shelf('gpu', 'bus', ['PCIe 4.0 x16']);
        $before = AttributeValue::query()->orderBy('id')->pluck('value')->all();
        $this->model(['ram' => self::MEMORY, 'ssd' => [['bus', 'PCI Express 4.0 x4', 'PCIe 4.0 x4']]]);

        $pass = app(ValuesPass::class)->start([], 'Admin');

        $this->assertSame(['running', [0, 3], 'Admin'], [$pass->status, ValuesPass::progress($pass), $pass->payload['by']]);
        $this->assertEqualsCanonicalizing(['ram', 'ssd', 'gpu'], $pass->payload['categories']);
        // One category is one job, and the next one is queued when it is done: in between the worker answers the chat.
        foreach ($pass->payload['categories'] as $index => $category) {
            Queue::assertPushed(GoOverCategoryValues::class, $index + 1);
            $this->assertSame($category, Queue::pushed(GoOverCategoryValues::class)->last()->category);
            $this->assertSame([$index, 3], ValuesPass::progress($pass->refresh()));
            // Until the last one is done there is no list, whatever was found so far.
            $this->assertSame([$pass->id, null], [app(ValuesPass::class)->running()?->id, app(ValuesPass::class)->waiting()]);
            $this->work(1);
        }
        Queue::assertPushedOn('default', GoOverCategoryValues::class);
        Queue::assertPushed(GoOverCategoryValues::class, 3);
        $this->assertEqualsCanonicalizing(['ram', 'ssd'], $this->asked);

        $this->assertSame(['completed', [3, 3], []], [$pass->refresh()->status, ValuesPass::progress($pass), $pass->result['failed']]);
        $this->assertNotNull($pass->executed_at);
        // What the model proposed is numbered first: those are the lines to check.
        $proposals = collect($pass->result['proposals']);
        $this->assertSame(range(1, 5), $proposals->pluck('number')->all());
        $this->assertSame(['model', 'model', 'model', 'model', 'spelling'], $proposals->pluck('by')->all());
        $this->assertEqualsCanonicalizing([
            ['ram', 'memory_type', 'DDR4 SDRAM', 'DDR4', 1], ['ram', 'buffered', 'No (unbuffered)', 'Unbuffered', 2], ['ram', 'buffered', 'No', 'Unbuffered', 1],
            ['ssd', 'bus', 'PCI Express 4.0 x4', 'PCIe 4.0 x4', 1], ['ram', 'memory_type', 'ddr 4', 'DDR4', 1],
        ], $proposals->map(fn (array $line): array => [$line['category'], $line['key'], $line['from'], $line['to'], $line['rows']])->all());
        // The cells of the filter are kept beside the words: that is what applying looks for.
        $this->assertEqualsCanonicalizing([['ddr4 sdram', 'ddr4'], ['no', 'unbuffered'], ['no', 'unbuffered'], ['pci express 4.0 x4', 'pcie 4.0 x4'], ['ddr 4', 'ddr4']],
            $proposals->map(fn (array $line): array => [$line['from_cell'], $line['to_cell']])->all());
        $this->assertSame($before, AttributeValue::query()->orderBy('id')->pluck('value')->all());
        $this->assertSame($pass->id, app(ValuesPass::class)->waiting()?->id);
        Queue::assertNotPushed(TranslateProductText::class);
    }

    public function test_only_the_categories_named_are_gone_over_each_with_the_kinds_under_it(): void
    {
        $this->memory();
        $this->shelf('laptops', 'bus', ['PCIe 4.0 x4', 'PCI Express 4.0 x4']);
        $values = app(ValuesPass::class);
        // Nothing stands there, so there is nothing to start.
        $this->assertNull($values->start(['cpu'], 'Admin'));
        $this->assertSame(0, AiOperation::query()->count());

        $pass = $values->start(['components'], 'Admin');

        $this->assertSame([['ram'], ['components']], [$pass->payload['categories'], $pass->payload['named']]);
    }

    public function test_a_category_whose_model_does_not_answer_is_named_and_the_others_are_done(): void
    {
        $this->memory();
        $this->shelf('ssd', 'bus', ['PCIe 4.0 x4', 'PCIe 4.0 x4', 'PCI Express 4.0 x4']);
        $this->model(['ram' => new RuntimeException('provider down'), 'ssd' => [['bus', 'PCI Express 4.0 x4', 'PCIe 4.0 x4']]]);
        $values = app(ValuesPass::class);

        $pass = $this->finished([]);

        $this->assertSame(['completed', ['ssd'], [['category' => 'ram', 'why' => 'model', 'error' => 'provider down']]],
            [$pass->status, $pass->result['done'], $pass->result['failed']]);
        // What needs no model is not proposed either: a category is gone over whole or named.
        $this->assertSame(['PCI Express 4.0 x4'], array_column($pass->result['proposals'], 'from'));
        $this->assertSame([$this->named('ram').': модель не ответила (provider down)'], $values->failures($pass));

        // When no category could be gone over, the pass has failed, and nothing waits for a word.
        $this->model(['ram' => new RuntimeException('provider down')]);
        $failed = $this->finished(['ram']);
        $this->assertSame(['failed', 'provider down', null], [$failed->status, $failed->error, $values->waiting()]);
    }

    public function test_a_job_that_dies_costs_its_category_and_the_pass_goes_on(): void
    {
        $this->memory();
        $this->shelf('ssd', 'bus', ['PCIe 4.0 x4', 'PCIe 4.0 x4', 'PCI Express 4.0 x4']);
        $this->shelf('gpu', 'bus', ['PCIe 4.0 x16', 'PCIe 4.0 x16']);
        $this->model([]);
        $pass = app(ValuesPass::class)->start([], 'Admin');
        [$first, $second, $third] = $pass->payload['categories'];

        $job = Queue::pushed(GoOverCategoryValues::class)->sole();
        $job->failed(new TimeoutExceededException('App\Jobs\GoOverCategoryValues has timed out.'));
        // The queue may bring the same job back once more, and a job may be marked failed twice: neither counts.
        $job->failed(new MaxAttemptsExceededException('App\Jobs\GoOverCategoryValues has been attempted too many times.'));
        app()->call([$job, 'handle']);

        Queue::assertPushed(GoOverCategoryValues::class, 2);
        $this->assertSame($second, Queue::pushed(GoOverCategoryValues::class)->last()->category);
        $this->worked = 1;
        $this->work(1);
        Queue::pushed(GoOverCategoryValues::class)->last()->failed(new MaxAttemptsExceededException('App\Jobs\GoOverCategoryValues has been attempted too many times.'));

        $this->assertSame(['completed', [$second], [$first => 'timeout', $third => 'stopped']],
            [$pass->refresh()->status, $pass->result['done'], array_column($pass->result['failed'], 'why', 'category')]);
        // The queue's words name a class of the program; the person is told what happened to the category.
        $this->assertSame([$this->named($first).': не хватило времени', $this->named($third).': работа прервалась'],
            app(ValuesPass::class)->failures($pass));
        Queue::assertPushed(GoOverCategoryValues::class, 3);
    }

    public function test_one_pass_runs_at_a_time_and_a_dead_one_holds_up_nobody(): void
    {
        $this->memory();
        $this->shelf('ssd', 'bus', ['PCIe 4.0 x4', 'PCI Express 4.0 x4']);
        $this->model([]);
        $values = app(ValuesPass::class);
        $first = $values->start([], 'Admin');
        $this->work(1);

        $this->travel(14)->minutes();
        $second = $values->start(['ram'], 'Another');
        $this->assertSame([$first->id, false, [1, 2]], [$second->id, $second->wasRecentlyCreated, ValuesPass::progress($second)]);
        Queue::assertPushed(GoOverCategoryValues::class, 2);

        // A quarter of an hour without a step: its worker is gone.
        $this->travel(2)->minutes();
        $this->assertNull($values->running());
        $third = $values->start(['ram'], 'Another');
        $this->assertNotSame($first->id, $third->id);
        $this->assertSame(['failed', 'Остановился: просмотрено категорий 1 из 2. Начат новый.'], [$first->refresh()->status, $first->error]);

        // The job it left in the queue comes back later and finds nothing to go on with.
        $late = Queue::pushed(GoOverCategoryValues::class)->get(1);
        $asked = count($this->asked);
        app()->call([$late, 'handle']);
        $late->failed(null);
        $this->assertSame([$asked, [1, 2], 'failed'], [count($this->asked), ValuesPass::progress($first->refresh()), $first->status]);
        Queue::assertPushed(GoOverCategoryValues::class, 3);
        $this->assertSame($third->id, $values->running()?->id);
    }

    public function test_a_category_in_hand_keeps_its_pass_alive_however_long_it_waited_its_turn(): void
    {
        $this->memory();
        $running = null;
        AttributeValueKeeperAgent::fake(function () use (&$running): array {
            $this->travel(10)->minutes();
            $running = app(ValuesPass::class)->running()?->id;

            return ['verdicts' => []];
        })->preventStrayPrompts();
        $pass = app(ValuesPass::class)->start([], 'Admin');
        // A long search was before it in the worker's queue.
        $this->travel(14)->minutes();

        $this->work();

        $this->assertSame([$pass->id, 'completed'], [$running, $pass->refresh()->status]);
    }

    public function test_a_message_handled_twice_starts_one_pass(): void
    {
        $this->memory();
        $this->shelf('ssd', 'bus', ['PCIe 4.0 x4', 'PCI Express 4.0 x4']);
        $this->model([]);
        $message = TelegramUpdate::query()->create(['update_id' => 970001, 'chat_id' => '98765', 'telegram_user_id' => '12345', 'text' => '…', 'payload' => [], 'status' => 'processing']);
        $values = app(ValuesPass::class);
        $first = $values->start(['ssd', 'ram'], '@operator', $message);
        $this->assertTrue(ValuesPass::isFor($first, $message, ['ram', 'ssd']));
        // Other categories asked for in the same message are another pass, and it was not started.
        $this->assertFalse(ValuesPass::isFor($values->start(['ram'], '@operator', $message), $message, ['ram']));
        $this->work();

        $again = $values->start(['ram', 'ssd'], '@operator', $message);

        $this->assertSame([$first->id, 'completed'], [$again->id, $again->status]);
        $this->assertSame([$message->id, '12345'], [$again->telegram_update_id, $again->telegram_user_id]);
        Queue::assertPushed(GoOverCategoryValues::class, 2);
    }

    public function test_what_was_shown_is_written_without_a_model_and_only_once(): void
    {
        $values = $this->memory();
        $values['DDR4']->update(['translations' => ['cs' => 'DDR4', 'uk' => 'DDR4', 'en' => 'DDR4']]);
        $this->model(['ram' => self::MEMORY]);
        $pass = $this->finished([]);
        $this->nobodyIsAsked();
        $runs = AiRun::query()->count();
        $all = ValuesPass::open($pass);

        $done = app(ValuesPass::class)->apply($pass, $all, 'Admin');

        $this->assertSame([[1, 2, 3, 4], [], [], 5, []], [$done['joined'], $done['changed'], $done['left'], $done['values'], $done['failed']]);
        $this->assertSame(['DDR4', 'ddr4', ['cs' => 'DDR4', 'uk' => 'DDR4', 'en' => 'DDR4']],
            [$values['DDR4 SDRAM']->refresh()->value, $values['DDR4 SDRAM']->normalized_value, $values['DDR4 SDRAM']->translations]);
        $this->assertSame('DDR4', $values['ddr 4']->refresh()->value);
        // An answer is left only by what repeats the value it goes to: the other note is a fact of its card.
        $this->assertSame(['Unbuffered', 'unbuffered', null], [$values['No']->refresh()->value, $values['No']->normalized_value, $values['No']->boolean_value]);
        $this->assertSame('Unbuffered', $values['No (unbuffered)']->refresh()->value);
        $this->assertSame('No, on-die only', $values['No, on-die only']->refresh()->value);
        $applied = ValuesPass::applied($pass->refresh()->result);
        $this->assertSame([[1, 2, 3, 4], [], [], 5, 'Admin'], [$applied['joined'], $applied['changed'], $applied['left'], $applied['values'], $applied['by']]);
        $this->assertNotNull($applied['at']);
        $this->assertNull(app(ValuesPass::class)->waiting());

        // The same word once more finds everything done and writes nothing.
        $written = AttributeValue::query()->max('updated_at');
        $this->travel(5)->minutes();
        $again = app(ValuesPass::class)->apply($pass, $all, 'Admin');
        $this->assertSame([[], [], [], 0, []], [$again['joined'], $again['changed'], $again['left'], $again['values'], $again['failed']]);
        $this->assertSame([[1, 2, 3, 4], 5], [ValuesPass::applied($pass->refresh()->result)['joined'], ValuesPass::applied($pass->result)['values']]);
        $this->assertSame($written, AttributeValue::query()->max('updated_at'));
        $this->assertSame($runs, AiRun::query()->count());
        // And the shelf itself has nothing left to join in spaces and case.
        $this->assertSame([], app(AttributeValueKeeper::class)->fileCategory($this->category('ram'), false, false));
    }

    public function test_a_product_left_without_a_translation_is_translated_once(): void
    {
        $values = $this->memory();
        // One card has both a value that is rewritten and another that is: it is still one request to the translator.
        $values['No']->update(['product_id' => $values['No (unbuffered)']->product_id, 'attribute_definition_id' => $this->definition('registered')->id]);
        $this->shelf('ram', 'registered', ['Unbuffered', 'Unbuffered']);
        $expected = AttributeValue::query()->where('value', 'No (unbuffered)')->pluck('product_id')->all();
        $this->model(['ram' => [...self::MEMORY, ['registered', 'No', 'Unbuffered']]]);
        $pass = $this->finished([]);

        app(ValuesPass::class)->apply($pass, ValuesPass::open($pass), 'Admin');

        // «Unbuffered» is a word a buyer reads and has no translation here; «DDR4» is a name and needs none.
        $this->assertSame(['Unbuffered', 'DDR4'], [$values['No']->refresh()->value, $values['DDR4 SDRAM']->refresh()->value]);
        $this->assertCount(2, $expected);
        $this->assertEqualsCanonicalizing($expected, Queue::pushed(TranslateProductText::class)->pluck('productId')->all());
    }

    public function test_what_was_left_out_stays_as_it_was_and_can_be_named_later(): void
    {
        $values = $this->memory();
        $this->model(['ram' => self::MEMORY]);
        $pass = $this->finished([]);
        $numbers = array_column($pass->result['proposals'], 'number', 'from');
        $service = app(ValuesPass::class);

        // Two lines of one answer go apart: each was shown by its own words.
        $done = $service->apply($pass, [$numbers['No'], $numbers['ddr 4']], 'Admin');

        $this->assertEqualsCanonicalizing([$numbers['No'], $numbers['ddr 4']], $done['joined']);
        $this->assertEqualsCanonicalizing([$numbers['No (unbuffered)'], $numbers['DDR4 SDRAM']], $done['left']);
        $this->assertSame(['Unbuffered', 'No (unbuffered)', 'DDR4', 'DDR4 SDRAM'], [$values['No']->refresh()->value, $values['No (unbuffered)']->refresh()->value,
            $values['ddr 4']->refresh()->value, $values['DDR4 SDRAM']->refresh()->value]);
        // Decided: nothing waits. A number named later still means the same change, without paying for a second look.
        $this->assertNull($service->waiting());
        $this->nobodyIsAsked();
        $later = $service->apply($pass, [$numbers['DDR4 SDRAM']], '@operator');
        $this->assertSame([[$numbers['DDR4 SDRAM']], [$numbers['No (unbuffered)']], 1], [$later['joined'], $later['left'], $later['values']]);
        $this->assertSame('DDR4', $values['DDR4 SDRAM']->refresh()->value);
        $this->assertSame([3, 3, '@operator'], [count(ValuesPass::applied($pass->result)['joined']), ValuesPass::applied($pass->result)['values'], ValuesPass::applied($pass->result)['by']]);
    }

    public function test_what_has_changed_since_it_was_shown_is_told_and_not_forced(): void
    {
        $this->shelf('ram', 'memory_type', ['DDR4', 'DDR4', 'DDR4', 'DDR4 SDRAM', 'ddr 4']);
        [$gone, $renamed, $spelled] = [$this->shelf('ssd', 'bus', ['PCIe 4.0 x4', 'PCIe 4.0 x4', 'PCI Express 4.0 x4']),
            $this->shelf('gpu', 'bus', ['PCIe 4.0 x16', 'PCI Express 4.0 x16']), $this->shelf('hdd', 'rotation', ['7200 rpm class', '7200RPM class'])];
        $this->model(['ram' => [['memory_type', 'DDR4 SDRAM', 'DDR4']], 'ssd' => [['bus', 'PCI Express 4.0 x4', 'PCIe 4.0 x4']],
            'gpu' => [['bus', 'PCI Express 4.0 x16', 'PCIe 4.0 x16']]]);
        $pass = $this->finished([]);
        $numbers = collect($pass->result['proposals'])->mapWithKeys(fn (array $line): array => [$line['category'].' '.$line['from'] => $line['number']]);
        $this->assertCount(5, $numbers);

        // The value was corrected by hand; the value it was to become is written nowhere any more; the one that stays is
        // now spelled another way by its card; and one more product came with a spelling the list has.
        $gone[2]->update(['value' => 'PCIe 3.0 x4']);
        $renamed[0]->update(['value' => 'PCIe 5.0 x16']);
        $spelled[0]->update(['value' => '7200 RPM class']);
        [$new] = $this->shelf('ram', 'memory_type', ['DDR4 SDRAM']);

        $done = app(ValuesPass::class)->apply($pass, ValuesPass::open($pass), 'Admin');

        $this->assertEqualsCanonicalizing([$numbers['ram DDR4 SDRAM'], $numbers['ram ddr 4']], $done['joined']);
        $this->assertEqualsCanonicalizing([$numbers['ssd PCI Express 4.0 x4'], $numbers['gpu PCI Express 4.0 x16'], $numbers['hdd 7200RPM class']], $done['changed']);
        // What still reads as it was shown is written on every card that carries it, and the count is the true one.
        $this->assertSame(['DDR4', 3], [$new->refresh()->value, $done['values']]);
        $this->assertSame(['PCIe 3.0 x4', 'PCI Express 4.0 x16', '7200RPM class'], [$gone[2]->refresh()->value, $renamed[1]->refresh()->value, $spelled[1]->refresh()->value]);
        // Told once and over: a change that is no longer there does not wait for a word.
        $this->assertSame([[], null], [ValuesPass::open($pass), app(ValuesPass::class)->waiting()]);
    }

    public function test_a_spelling_the_model_sent_further_is_the_models_word_and_goes_alone(): void
    {
        [, , , $long, , $glued] = $this->shelf('ram', 'memory_type', ['DDR4', 'DDR4', 'DDR4', 'DDR4 SDRAM', 'DDR4 SDRAM', 'DDR4SDRAM']);
        $this->model(['ram' => [['memory_type', 'DDR4 SDRAM', 'DDR4']]]);

        $pass = $this->finished([]);

        // By its spaces it is «DDR4 SDRAM»; that this is «DDR4» only the model said, so both lines are among those to check.
        $this->assertSame([['DDR4SDRAM', 'DDR4', 'model'], ['DDR4 SDRAM', 'DDR4', 'model']],
            array_map(fn (array $line): array => [$line['from'], $line['to'], $line['by']], collect($pass->result['proposals'])->sortBy('rows')->values()->all()));
        // Each line is the whole of what it says: taken without the other, it still ends where it was shown to.
        $number = collect($pass->result['proposals'])->firstWhere('from', 'DDR4SDRAM')['number'];
        $this->assertSame([[$number], 1], [($done = app(ValuesPass::class)->apply($pass, [$number], 'Admin'))['joined'], $done['values']]);
        $this->assertSame(['DDR4', 'DDR4 SDRAM'], [$glued->refresh()->value, $long->refresh()->value]);
    }

    public function test_what_became_a_number_meanwhile_is_not_joined(): void
    {
        [$number, $words] = $this->shelf('ram', 'amount', ['8 GB', 'Eight gigabytes', 'Eight gigabytes']);
        $this->model(['ram' => [['amount', '8 GB', 'Eight gigabytes']]]);
        $pass = $this->finished([]);
        $this->assertCount(1, $pass->result['proposals']);
        // The characteristic was made a number: its «8 GB» is a row of the filter by itself and is never joined.
        $this->definition('amount')->update(['data_type' => 'number', 'default_unit' => 'GB']);

        $done = app(ValuesPass::class)->apply($pass, ValuesPass::open($pass), 'Admin');

        $this->assertSame([[], [1], 0], [$done['joined'], $done['changed'], $done['values']]);
        $this->assertSame([8.0, 'Eight gigabytes'], [(float) $number->refresh()->numeric_value, $words->refresh()->value]);
    }

    public function test_a_category_that_could_not_be_written_is_named_and_the_same_word_finishes_it(): void
    {
        $memory = $this->memory();
        [, , $long] = $this->shelf('ssd', 'bus', ['PCIe 4.0 x4', 'PCIe 4.0 x4', 'PCI Express 4.0 x4']);
        $this->model(['ram' => self::MEMORY, 'ssd' => [['bus', 'PCI Express 4.0 x4', 'PCIe 4.0 x4']]]);
        $pass = $this->finished([]);
        $broken = true;
        AttributeValue::updating(function (AttributeValue $value) use (&$broken, $memory): void {
            if ($broken && $value->is($memory['No'])) {
                throw new RuntimeException('disk full');
            }
        });
        $values = app(ValuesPass::class);

        $done = $values->apply($pass, ValuesPass::open($pass), 'Admin');

        // Its transaction took back what was written before the failure; the other category is done.
        $this->assertSame([[$this->named('ram').': disk full'], 1, 1], [$done['failed'], count($done['joined']), $done['values']]);
        $this->assertSame(['PCIe 4.0 x4', 'DDR4 SDRAM', 'ddr 4'], [$long->refresh()->value, $memory['DDR4 SDRAM']->refresh()->value, $memory['ddr 4']->refresh()->value]);
        $this->assertCount(4, ValuesPass::open($pass));
        $this->assertSame($pass->id, $values->waiting()?->id);

        $broken = false;
        $rest = $values->apply($pass, ValuesPass::open($pass), 'Admin');
        $this->assertSame([4, 5, [], []], [count($rest['joined']), $rest['values'], $rest['failed'], ValuesPass::open($pass)]);
        $this->assertSame([5, 6], [count(ValuesPass::applied($pass->result)['joined']), ValuesPass::applied($pass->result)['values']]);
    }

    /** The site stands behind a proxy that cuts a request after a hundred seconds, and applying runs inside one. */
    public function test_hundreds_of_changes_are_written_within_a_request(): void
    {
        $this->model([]);
        foreach (range(1, 300) as $number) {
            $this->shelf(['ram', 'ssd', 'gpu'][$number % 3], 'marking_'.intdiv($number, 60), ["Series {$number} type A", "Series {$number} type A", "SERIES {$number} TYPE-A", "series {$number}  typeA"]);
        }
        $pass = $this->finished([]);
        $this->assertCount(300, $pass->result['proposals']);
        $started = microtime(true);

        $done = app(ValuesPass::class)->apply($pass, ValuesPass::open($pass), 'Admin');

        $this->assertSame([300, 300], [count($done['joined']), $done['values']]);
        $this->assertLessThan(30, microtime(true) - $started);
    }

    /** @return array<string, AttributeValue> a value of each spelling, by the spelling */
    private function memory(): array
    {
        return collect(['memory_type' => ['DDR4', 'DDR4', 'DDR4', 'DDR4 SDRAM', 'ddr 4'],
            'buffered' => ['Unbuffered', 'Unbuffered', 'No (unbuffered)', 'No (unbuffered)', 'No', 'No, on-die only']])
            ->flatMap(fn (array $spellings, string $key): array => $this->shelf('ram', $key, $spellings))->reverse()->keyBy('value')->all();
    }

    /**
     * A product for each value, all on one shelf.
     *
     * @param  list<string>  $spellings
     * @return list<AttributeValue>
     */
    private function shelf(string $category, string $key, array $spellings): array
    {
        return array_map(fn (string $value): AttributeValue => AttributeValue::query()->create(['attribute_definition_id' => $this->definition($key)->id, 'value' => $value,
            'product_id' => Product::query()->create(['title' => 'X-'.Product::query()->count(), 'category_id' => $this->category($category)->id,
                'product_type' => 'component', 'status' => 'published', 'is_active' => true])->id]), $spellings);
    }

    /** @param  array<string, list<array{0: string, 1: string, 2: string}>|Throwable>  $answers  by category: the characteristic, the value, what it is written as */
    private function model(array $answers): void
    {
        AttributeValueKeeperAgent::fake(function (string $prompt) use ($answers): array {
            $category = rtrim(Str::afterLast(json_decode($prompt, true)['category'], '('), ')');
            $this->asked[] = $category;
            $answer = $answers[$category] ?? [];
            if ($answer instanceof Throwable) {
                throw $answer;
            }

            return ['verdicts' => array_map(fn (array $line): array => ['key' => $line[0], 'value' => $line[1], 'write_as' => $line[2], 'reason' => 'The same fact.'], $answer)];
        })->preventStrayPrompts();
    }

    private function nobodyIsAsked(): void
    {
        AttributeValueKeeperAgent::fake(fn () => throw new RuntimeException('must not be asked'))->preventStrayPrompts();
    }

    /** @param  list<string>  $categories */
    private function finished(array $categories): AiOperation
    {
        $pass = app(ValuesPass::class)->start($categories, 'Admin');
        $this->work();

        return $pass->refresh();
    }

    /** What the worker does: the jobs in the queue, one after another, the ones they queue included. */
    private function work(int $jobs = PHP_INT_MAX): void
    {
        for (; $jobs > 0 && ($job = Queue::pushed(GoOverCategoryValues::class)->get($this->worked)) !== null; $jobs--) {
            $this->worked++;
            app()->call([$job, 'handle']);
        }
    }

    private function definition(string $key): AttributeDefinition
    {
        return AttributeDefinition::query()->firstOrCreate(['key' => $key], ['label' => $key, 'data_type' => 'text', 'is_filterable' => true]);
    }

    /** The category as the chat and the admin name it. */
    private function named(string $slug): string
    {
        return (string) LocalizedName::of($this->category($slug));
    }

    private function category(string $slug): Category
    {
        return Category::query()->where('slug', $slug)->firstOrFail();
    }
}
