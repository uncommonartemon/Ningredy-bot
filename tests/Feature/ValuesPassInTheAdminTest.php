<?php

namespace Tests\Feature;

use App\Ai\Agents\AttributeValueKeeperAgent;
use App\Filament\Resources\AiOperations\Pages\ListAiOperations;
use App\Filament\Resources\AiOperations\Pages\ViewAiOperation;
use App\Filament\Resources\AttributeDefinitions\Pages\ListAttributeDefinitions;
use App\Jobs\GoOverCategoryValues;
use App\Jobs\TranslateProductText;
use App\Models\AiOperation;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalog\ValuesPass;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\Constraints\SeeInOrder;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Decision of 2026-12-22: the values of the catalog put in order by a button of the characteristics. Its window has a
 * state for each state of the last pass - which categories to go over, how far the pass is, what it found - and turns
 * from one into the next by itself.
 */
class ValuesPassInTheAdminTest extends TestCase
{
    use RefreshDatabase;

    private int $worked = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->actingAs(User::factory()->create(['name' => 'Admin', 'is_admin' => true]));
        foreach (['buffered' => 'Буферизация', 'marking' => 'Маркировка', 'latency' => 'Задержка'] as $key => $name) {
            AttributeDefinition::query()->updateOrCreate(['key' => $key], ['label' => $key, 'data_type' => 'text', 'is_filterable' => true, 'translations' => ['ru' => $name]]);
        }
        foreach (['ram' => 'ОЗУ', 'gpu' => 'Видеокарты'] as $slug => $name) {
            $this->category($slug)->translations()->updateOrCreate(['locale' => 'ru'], ['name' => $name]);
        }
    }

    public function test_the_button_asks_which_categories_and_a_press_only_starts_the_work(): void
    {
        $this->memory();
        $this->shelf('gpu', 'marking', ['A', 'B']);

        $page = Livewire::test(ListAttributeDefinitions::class)->mountAction('fileValues')
            ->assertMountedActionModalSee('Свести значения')->assertMountedActionModalSee('это платный запрос на каждую категорию')->assertMountedActionModalSee('Все категории с товарами')->assertMountedActionModalDontSee('Прошлый');
        $this->assertSame(['fileValues'], $this->windows($page));
        $page->setActionData(['categories' => [$this->category('ram')->id]])->callMountedAction()->assertHasNoActionErrors();

        // The request that started it did none of the work: it is one job for the worker.
        Queue::assertPushed(GoOverCategoryValues::class, 1);
        $pass = app(ValuesPass::class)->running();
        $this->assertSame([['ram'], 'Admin', null, [0, 1]], [$pass->payload['categories'], $pass->payload['by'], $pass->telegram_update_id, ValuesPass::progress($pass)]);
        $this->assertSame(['valuesRunning'], $this->windows($page));
        $page->assertMountedActionModalSee('Просмотрено категорий: 0 из 1.');
    }

    public function test_nothing_is_started_where_there_are_no_products(): void
    {
        $page = Livewire::test(ListAttributeDefinitions::class)->mountAction('fileValues')
            ->setActionData(['categories' => [$this->category('gpu')->id]])->callMountedAction();

        $page->assertHasActionErrors(['categories'])->assertMountedActionModalSee('Здесь нет товаров: сравнивать нечего.');
        $this->assertSame(['fileValues'], $this->windows($page));
        Queue::assertNotPushed(GoOverCategoryValues::class);
        $this->assertSame(0, AiOperation::query()->count());
    }

    public function test_the_window_of_a_running_pass_tells_how_far_it_is_and_turns_into_what_was_found(): void
    {
        $this->memory();
        $this->shelf('gpu', 'marking', ['A', 'B']);
        app(ValuesPass::class)->start([], '@operator');
        $this->work(1);

        $page = Livewire::test(ListAttributeDefinitions::class)->mountAction('fileValues');

        // Started in the chat, it is the same one pass here: nothing to start and nothing to apply.
        $this->assertSame(['valuesRunning'], $this->windows($page));
        $page->assertMountedActionModalSee('Просмотрено категорий: 1 из 2.')->assertMountedActionModalSeeHtml('wire:poll.5s="valuesPassMoved"')->assertMountedActionModalDontSee('Найти разные написания')->assertMountedActionModalDontSee('Применить отмеченное');
        $page->call('valuesPassMoved');
        $this->assertSame(['valuesRunning'], $this->windows($page));

        $this->work(1);
        $page->call('valuesPassMoved');

        $this->assertSame(['valuesFound'], $this->windows($page));
        $this->assertReads($page, ['Просмотрено категорий: 2. Можно свести написаний: 3, значений: 4.', 'Предложила модель — проверьте', 'ОЗУ',
            'Буферизация: «No (unbuffered)» → «Unbuffered», значений: 2', 'Буферизация: «No» → «Unbuffered», значений: 1',
            'Разница только в пробелах, регистре и знаках', 'ОЗУ', 'Маркировка: «ddr 4» → «DDR4», значений: 1', 'Применить отмеченное', 'Искать заново', 'Закрыть']);
        $this->assertSame(['take' => ['c0' => ['1', '2'], 'c1' => ['3']]], $page->get('mountedActions.0.data'));
        // With the window closed the question of an open page has nothing to answer.
        $page->call('unmountAction')->call('valuesPassMoved');
        $this->assertSame([], $this->windows($page));
    }

    public function test_the_ticked_lines_are_written_and_the_others_stay_as_they_were(): void
    {
        $values = $this->memory();
        $this->found();
        AttributeValueKeeperAgent::fake(fn () => throw new RuntimeException('must not be asked'))->preventStrayPrompts();
        $page = Livewire::test(ListAttributeDefinitions::class)->mountAction('fileValues');
        $this->assertSame(['valuesFound'], $this->windows($page));

        // Everything unticked is no decision: the list stays open.
        $page->setActionData(['take' => ['c0' => [], 'c1' => []]])->callMountedAction()->assertNotified('Ничего не отмечено');
        $this->assertSame(['valuesFound'], $this->windows($page));
        $this->assertCount(3, ValuesPass::open(app(ValuesPass::class)->last()));

        $page->setActionData(['take' => ['c0' => ['2'], 'c1' => ['3']]])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Сведено написаний: 2, значений: 2');

        $this->assertSame([], $this->windows($page));
        $this->assertSame(['Unbuffered', 'DDR4', 'No (unbuffered)'], [$values['No']->refresh()->value, $values['ddr 4']->refresh()->value, $values['No (unbuffered)']->refresh()->value]);
        $applied = ValuesPass::applied(app(ValuesPass::class)->last()->result);
        $this->assertEqualsCanonicalizing([2, 3], $applied['joined']);
        $this->assertSame([[1], 'Admin'], [$applied['left'], $applied['by']]);
        Queue::assertPushed(TranslateProductText::class);

        // Decided, the list is over: the button offers a new search and says what came of the last one.
        Livewire::test(ListAttributeDefinitions::class)->mountAction('fileValues')
            ->assertMountedActionModalSee('Прошлый раз ('.Carbon::now()->format('d.m.Y H:i').', Admin) сведено написаний: 2, значений: 2.')->assertMountedActionModalSee('Найти разные написания');
    }

    public function test_what_changed_since_and_what_could_not_be_written_is_told(): void
    {
        $values = $this->memory();
        [, , $changed] = $this->shelf('ram', 'latency', ['Up to <5 ms', 'Up to <5 ms', 'up to  <5 ms']);
        [, , $card] = $this->shelf('gpu', 'marking', ['Series A', 'Series A', 'series  A']);
        $this->found();
        $page = Livewire::test(ListAttributeDefinitions::class)->mountAction('fileValues')->assertMountedActionModalSee('Задержка: «up to  <5 ms» → «Up to <5 ms», значений: 1');
        $changed->update(['value' => 'Up to 10 ms']);
        AttributeValue::updating(fn (AttributeValue $value) => $value->is($card) ? throw new RuntimeException('disk full') : null);
        $ticks = $page->get('mountedActions.0.data.take');

        $page->setActionData(['take' => [...$ticks, 'c0' => ['1']]])->callMountedAction()->assertHasNoActionErrors();

        // It stays until it is read, and a value is shown as it is written, whatever signs it has.
        $page->assertNotified(Notification::make()->warning()->persistent()->title('Сведено написаний: 2, значений: 3')
            ->body('Осталось как было: 1.<br>Изменились после поиска и не тронуты (1): ОЗУ · Задержка: «up to  &lt;5 ms» → «Up to &lt;5 ms»<br>Не записано — Видеокарты: disk full'));
        $this->assertSame(['Up to 10 ms', 'series  A', 'DDR4'], [$changed->refresh()->value, $card->refresh()->value, $values['ddr 4']->refresh()->value]);
        // What was not written waits for the same word: the list has only that left.
        $again = Livewire::test(ListAttributeDefinitions::class)->mountAction('fileValues');
        $this->assertSame(['valuesFound'], $this->windows($again));
        $again->assertMountedActionModalSee('Маркировка: «series  A» → «Series A», значений: 1')->assertMountedActionModalDontSee('Буферизация');
    }

    public function test_a_list_can_be_put_aside_for_a_new_search_and_waits_until_one_is_started(): void
    {
        $this->memory();
        $pass = $this->found();
        $page = Livewire::test(ListAttributeDefinitions::class)->mountAction('fileValues');

        $page->callAction([TestAction::make('findAnew')])->assertHasNoActionErrors();

        $this->assertSame(['fileValues'], $this->windows($page));
        $page->assertMountedActionModalSee('не применён, в нём написаний: 3.');
        // Closed without a search, nothing is lost.
        $this->assertSame($pass->id, app(ValuesPass::class)->waiting()?->id);
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(['valuesRunning'], $this->windows($page));
        $this->assertNotSame($pass->id, app(ValuesPass::class)->running()?->id);
    }

    public function test_a_list_applied_elsewhere_meanwhile_is_not_applied_again(): void
    {
        $values = $this->memory();
        $pass = $this->found();
        $page = Livewire::test(ListAttributeDefinitions::class)->mountAction('fileValues');
        app(ValuesPass::class)->apply($pass, [3], '@operator');

        $page->callMountedAction()->assertNotified('Этот список уже применён или заменён новым');

        // The rest was left out on purpose there; the window shows how things stand now.
        $this->assertSame('No', $values['No']->refresh()->value);
        $this->assertSame(['fileValues'], $this->windows($page));
        $page->assertMountedActionModalSee('@operator) сведено написаний: 1, значений: 1.');
    }

    public function test_the_previous_pass_is_told_in_one_line_whatever_came_of_it(): void
    {
        $this->shelf('ram', 'marking', ['A', 'B']);
        $this->shelf('gpu', 'marking', ['A', 'B']);
        $line = fn (): Testable => Livewire::test(ListAttributeDefinitions::class)->mountAction('fileValues');
        // The clock stands still: the line names the minute of each pass, and a minute that turned between them failed the test.
        $this->travelTo(Carbon::now()->startOfMinute());
        $at = Carbon::now()->format('d.m.Y H:i');

        $this->model(fn (string $prompt) => str_contains($prompt, '(gpu)') ? throw new RuntimeException('provider down') : []);
        $this->found();
        $line()->assertMountedActionModalSee("Прошлый раз ({$at}, Admin) сводить было нечего. Не просмотрены: Видеокарты: модель не ответила (provider down)");

        $this->model(fn () => throw new RuntimeException('provider down'));
        $this->found();
        $line()->assertMountedActionModalSee("Прошлый поиск ({$at}, Admin) не удался. ОЗУ, Видеокарты: модель не ответила (provider down)");

        app(ValuesPass::class)->start([], 'Admin');
        $this->travel(16)->minutes();
        $page = $line()->assertMountedActionModalSee("Прошлый поиск ({$at}, Admin) остановился: просмотрено категорий 0 из 2.");
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(['valuesRunning'], $this->windows($page));
    }

    public function test_the_categories_that_were_not_gone_over_are_named_above_the_list(): void
    {
        $this->memory();
        $this->shelf('gpu', 'marking', ['A', 'B']);
        $this->model(fn (string $prompt) => str_contains($prompt, '(gpu)') ? throw new RuntimeException('provider down') : []);
        $this->found();

        $page = Livewire::test(ListAttributeDefinitions::class)->mountAction('fileValues');

        $this->assertReads($page, ['Просмотрено категорий: 1. Можно свести написаний: 1, значений: 1.', 'Не просмотрены', 'Видеокарты: модель не ответила (provider down)', '«ddr 4» → «DDR4»']);
        // The model proposed nothing here, so there is nothing to be checked.
        $page->assertMountedActionModalDontSee('Предложила модель — проверьте');
    }

    public function test_the_window_speaks_the_language_of_the_admin(): void
    {
        $this->memory();
        $this->found();
        foreach (['cs' => ['Sjednotit hodnoty', 'Navrhl model – zkontrolujte', '„ddr 4“ → „DDR4“, hodnot: 1'], 'uk' => ['Звести значення', 'Запропонувала модель — перевірте', '«ddr 4» → «DDR4», значень: 1'],
            'en' => ['Unify values', 'Proposed by the model — check these', '"ddr 4" → "DDR4", values: 1'], 'ru' => ['Свести значения', 'Предложила модель — проверьте', '«ddr 4» → «DDR4», значений: 1']] as $locale => $words) {
            app()->setLocale($locale);
            $page = Livewire::test(ListAttributeDefinitions::class)->mountAction('fileValues');
            foreach ($words as $text) {
                $page->assertMountedActionModalSee($text);
            }
        }
    }

    public function test_a_pass_is_in_the_journal_of_operations(): void
    {
        $this->memory();
        $pass = $this->found();

        Livewire::test(ListAiOperations::class)->assertCanSeeTableRecords([$pass])->assertSee('ValuesPass');
        Livewire::test(ViewAiOperation::class, ['record' => $pass->id])->assertOk()->assertSee('values_pass');
    }

    /** @return array<string, AttributeValue> a value of each spelling, by the spelling */
    private function memory(): array
    {
        $this->model(fn (): array => ['No' => 'Unbuffered']);

        return collect([...$this->shelf('ram', 'buffered', ['Unbuffered', 'Unbuffered', 'Unbuffered', 'Unbuffered', 'No (unbuffered)', 'No (unbuffered)', 'No']),
            ...$this->shelf('ram', 'marking', ['DDR4', 'DDR4', 'ddr 4'])])->keyBy('value')->all();
    }

    /**
     * A product for each value, all on one shelf.
     *
     * @param  list<string>  $spellings
     * @return list<AttributeValue>
     */
    private function shelf(string $category, string $key, array $spellings): array
    {
        return array_map(fn (string $value): AttributeValue => AttributeValue::query()->create(['attribute_definition_id' => AttributeDefinition::query()->where('key', $key)->value('id'),
            'value' => $value, 'product_id' => Product::query()->create(['title' => 'X-'.Product::query()->count(), 'category_id' => $this->category($category)->id,
                'product_type' => 'component', 'status' => 'published', 'is_active' => true])->id]), $spellings);
    }

    /** @param  callable(string): array<string, string>  $says  the spelling the model chooses for a value, by the value; the rest stay their own */
    private function model(callable $says): void
    {
        AttributeValueKeeperAgent::fake(function (string $prompt) use ($says): array {
            $chosen = $says($prompt);

            return ['verdicts' => collect(json_decode($prompt, true)['characteristics'])->flatMap(fn (array $asked): array => array_map(fn (string $value): array => [
                'key' => $asked['key'], 'value' => $value, 'write_as' => $chosen[$value] ?? $value, 'reason' => 'The same fact.'], $asked['candidates']))->all()];
        })->preventStrayPrompts();
    }

    /** A pass over the whole catalog that is over. */
    private function found(): AiOperation
    {
        $pass = app(ValuesPass::class)->start([], 'Admin');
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

    /** @param  list<string>  $texts  what the open window says, in this order */
    private function assertReads(Testable $page, array $texts): void
    {
        $this->assertThat(array_map(e(...), $texts), new SeeInOrder($page->getMountedActionModalHtml()));
    }

    /** @return list<string> the windows open on the page, by the name of their action */
    private function windows(Testable $page): array
    {
        return array_column($page->get('mountedActions') ?? [], 'name');
    }

    private function category(string $slug): Category
    {
        return Category::query()->where('slug', $slug)->firstOrFail();
    }
}
