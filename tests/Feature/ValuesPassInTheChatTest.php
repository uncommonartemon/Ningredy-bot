<?php

namespace Tests\Feature;

use App\Ai\Agents\AttributeValueKeeperAgent;
use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\ManageCharacteristicDictionary;
use App\Jobs\GoOverCategoryValues;
use App\Jobs\TranslateProductText;
use App\Models\AiOperation;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\TelegramUpdate;
use App\Services\Catalog\ValuesPass;
use App\Services\Telegram\TelegramClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Ai\Tools\Request;
use RuntimeException;
use Tests\TestCase;

/**
 * Decision of 2026-12-22: the values of the catalog put in order by a phrase in the chat. The bot goes over the
 * categories, sends the numbered list «было → станет» itself, and writes it - whole or in part - on a word that came
 * after the list.
 */
class ValuesPassInTheChatTest extends TestCase
{
    use RefreshDatabase;

    private int $updates = 0;

    private bool $telegramIsDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        // The passes run as they do in the worker; a translation is another model's work.
        Queue::fake([TranslateProductText::class]);
        config(['services.telegram.bot_token' => 'test-token', 'services.telegram.allowed_user_ids' => ['12345']]);
        Http::fake(['https://api.telegram.org/*' => fn () => $this->telegramIsDown ? Http::response(['ok' => false], 400)
            : Http::response(['ok' => true, 'result' => ['message_id' => 777]])]);
        Category::query()->where('slug', 'ram')->firstOrFail()->translations()->updateOrCreate(['locale' => 'ru'], ['name' => 'ОЗУ']);
        AttributeDefinition::query()->updateOrCreate(['key' => 'buffered'], ['label' => 'Buffering', 'data_type' => 'text', 'is_filterable' => true, 'translations' => ['ru' => 'Буферизация']]);
        AttributeDefinition::query()->updateOrCreate(['key' => 'marking'], ['label' => 'Marking', 'data_type' => 'text', 'is_filterable' => true, 'translations' => ['ru' => 'Маркировка']]);
    }

    public function test_the_phrase_starts_a_pass_and_the_bot_sends_the_numbered_list_itself(): void
    {
        $this->memory();
        $this->shelf('gpu', 'marking', ['A', 'B']);

        $answer = $this->ask(['action' => 'values']);

        $this->assertSame([true, true, false, 2], [$answer['ok'], $answer['started'], $answer['written'], $answer['categories']]);
        $this->assertSame([<<<'TEXT'
            Просмотрено категорий: 2. Можно свести написаний: 3, значений: 4.
            Первые 2 предложила модель — проверьте их; у остальных разница только в пробелах, регистре и знаках.

            1. ОЗУ · Буферизация: «No (unbuffered)» → «Unbuffered» (2)
            2. ОЗУ · Буферизация: «No» → «Unbuffered» (1)
            3. ОЗУ · Маркировка: «ddr 4» → «DDR4» (1)

            Пока ничего не изменено: скажите «примени» — сведу всё, «примени, кроме 2» или «только 1» — часть.
            TEXT], $this->sent());
        $this->assertSame(['No (unbuffered)', 'No (unbuffered)', 'No', 'ddr 4'], AttributeValue::query()->orderBy('id')->whereIn('value', ['No', 'No (unbuffered)', 'ddr 4'])->pluck('value')->all());
        // The pass stands in the journal of operations, with the message it was asked for in.
        $pass = AiOperation::query()->where('action', ValuesPass::ACTION)->sole();
        $this->assertSame(['ValuesPass', 'completed', '12345', '@operator'], [$pass->tool, $pass->status, $pass->telegram_user_id, $pass->payload['by']]);
        $this->assertNotNull($pass->telegram_update_id);
    }

    public function test_the_categories_named_are_the_ones_gone_over(): void
    {
        $this->memory();
        $this->shelf('gpu', 'marking', ['A', 'B']);

        $this->assertSame(1, $this->ask(['action' => 'values', 'category' => ['gpu']])['categories']);
        $this->assertSame(['Просмотрено категорий: 1 — каждое значение написано одним способом, сводить нечего.'], $this->sent());
        $nothing = $this->ask(['action' => 'values_apply']);
        $this->assertSame([false, false, 'nothing_to_join', []], [$nothing['ok'], $nothing['written'], $nothing['problems'][0]['reason'], $nothing['problems'][0]['not_looked_at']]);

        $unknown = $this->ask(['action' => 'values', 'category' => ['ram', 'memory']]);
        $this->assertSame(['category_not_found', ['memory']], [$unknown['problems'][0]['reason'], $unknown['problems'][0]['category']]);
        $empty = $this->ask(['action' => 'values', 'category' => ['cpu']]);
        $this->assertSame(['no_products', ['cpu']], [$empty['problems'][0]['reason'], $empty['problems'][0]['category']]);
        $this->assertSame(1, AiOperation::query()->where('action', ValuesPass::ACTION)->count());
    }

    public function test_the_list_fits_one_message_and_tells_how_many_lines_follow(): void
    {
        foreach (range(100, 219) as $number) {
            $this->shelf('ram', 'marking', ["Series {$number} for desktop computers", "SERIES {$number} for desktop computers type"]);
            $this->shelf('gpu', 'marking', ["Series {$number} of cards", "Series {$number} of cards", "SERIES-{$number} of cards"]);
        }
        $this->model(fn (string $value): ?string => preg_match('/^SERIES (\d+) for desktop computers type$/', $value, $found) === 1 ? "Series {$found[1]} for desktop computers" : null);

        $this->ask(['action' => 'values']);

        [$text] = $this->sent();
        $this->assertLessThanOrEqual(TelegramClient::TEXT_LIMIT, mb_strlen($text));
        $this->assertGreaterThan(TelegramClient::TEXT_LIMIT - 200, mb_strlen($text));
        $this->assertStringStartsWith('Просмотрено категорий: 2. Можно свести написаний: 120, значений: 120.', $text);
        $this->assertSame(1, preg_match('/^(\d+)\. [^\n]+\n…и ещё (\d+), все — в админке: «Характеристики» → «Свести значения»\.\n\n(Пока ничего не изменено: .+)$/mu', $text, $tail));
        $this->assertSame(120, (int) $tail[1] + (int) $tail[2]);
        $this->assertStringContainsString('«примени, кроме 3 и 7» или «только 1-5»', $tail[3]);

        // Asked for the rest, the bot goes on from the number it is told.
        $rest = $this->ask(['action' => 'values_show', 'from' => (int) $tail[1] + 1]);
        $this->assertSame([true, true, (int) $tail[1] + 1], [$rest['ok'], $rest['sent'], $rest['first']]);
        $this->assertStringContainsString("\n\n".((int) $tail[1] + 1).'. ОЗУ · Маркировка: ', $this->sent()[1]);
        $this->assertSame(120, $rest['last'] + $rest['more']);
        $beyond = $this->ask(['action' => 'values_show', 'from' => 121]);
        $this->assertSame(['no_such_numbers', 120], [$beyond['problems'][0]['reason'], $beyond['problems'][0]['last']]);
        $this->assertCount(2, $this->sent());
    }

    public function test_nothing_is_applied_before_the_list_was_sent_nor_by_the_message_that_started_the_pass(): void
    {
        Queue::fake();
        $values = $this->memory();
        $this->assertSame('never_looked', $this->ask(['action' => 'values_apply'])['problems'][0]['reason']);
        $first = $this->message();
        $this->ask(['action' => 'values'], $first);

        $hasty = $this->message();
        $running = $this->ask(['action' => 'values_apply'], $hasty);
        $this->assertSame([false, false, 'still_running', 0, 1], [$running['ok'], $running['written'], $running['problems'][0]['reason'], $running['problems'][0]['done'], $running['problems'][0]['of']]);
        $this->assertSame('still_running', $this->ask(['action' => 'values_show'])['problems'][0]['reason']);
        app()->call([Queue::pushed(GoOverCategoryValues::class)->sole(), 'handle']);
        $this->assertCount(1, $this->sent());

        // Neither the message that asked for the list nor one written before it came is a word on it.
        foreach ([$first, $hasty] as $early) {
            $refused = $this->ask(['action' => 'values_apply'], $early);
            $this->assertSame([false, false, 'not_shown'], [$refused['ok'], $refused['written'], $refused['problems'][0]['reason']]);
        }
        $this->assertSame('ddr 4', $values['ddr 4']->refresh()->value);
        $this->nobodyIsAsked();

        $done = $this->ask(['action' => 'values_apply']);

        $this->assertSame([true, true, 3, 4, [], [], []], [$done['ok'], $done['written'], $done['joined'], $done['values'], $done['left'], $done['changed_since'], $done['not_written']]);
        $this->assertSame(['DDR4', 'Unbuffered'], [$values['ddr 4']->refresh()->value, $values['No']->refresh()->value]);
        $operation = AiOperation::query()->findOrFail($done['operation_id']);
        $this->assertSame(['ManageCharacteristicDictionary', 'apply_values', 'completed'], [$operation->tool, $operation->action, $operation->status]);
        $this->assertSame('@operator', ValuesPass::applied(AiOperation::query()->where('action', ValuesPass::ACTION)->sole()->result)['by']);
    }

    public function test_a_list_found_from_the_admin_is_applied_here_only_after_the_chat_saw_it(): void
    {
        $values = $this->memory();
        app(ValuesPass::class)->start([], 'Admin');
        // Nobody asked for it in a chat, so no chat is written to.
        $this->assertSame([], $this->sent());

        $asking = $this->message();
        $this->assertSame('not_shown', $this->ask(['action' => 'values_apply'], $asking)['problems'][0]['reason']);
        $shown = $this->ask(['action' => 'values_show'], $asking);
        $this->assertSame([true, true, 1, 3, 0], [$shown['ok'], $shown['sent'], $shown['first'], $shown['last'], $shown['more']]);
        $this->assertSame('not_shown', $this->ask(['action' => 'values_apply'], $asking)['problems'][0]['reason']);
        $this->assertSame('ddr 4', $values['ddr 4']->refresh()->value);

        $this->assertSame(3, $this->ask(['action' => 'values_apply'])['joined']);
    }

    public function test_the_numbers_are_left_out_or_taken_and_what_is_unclear_is_asked_about(): void
    {
        $values = $this->memory();
        $this->ask(['action' => 'values']);

        foreach ([[['only' => 'первые'], 'unclear_numbers'], [['except' => 'третья'], 'unclear_numbers'], [['only' => '2-9'], 'no_such_numbers'],
            [['except' => '4'], 'no_such_numbers'], [['except' => '1-3'], 'nothing_chosen'], [['only' => '2', 'except' => '2'], 'nothing_chosen']] as [$said, $reason]) {
            $refused = $this->ask(['action' => 'values_apply', ...$said]);
            $this->assertSame([false, false, $reason], [$refused['ok'], $refused['written'], $refused['problems'][0]['reason']]);
        }
        $this->assertSame(['ddr 4', 'No'], [$values['ddr 4']->refresh()->value, $values['No']->refresh()->value]);

        $done = $this->ask(['action' => 'values_apply', 'except' => '1']);
        $this->assertSame([2, 2, [1]], [$done['joined'], $done['values'], $done['left']]);
        $this->assertSame(['DDR4', 'Unbuffered', 'No (unbuffered)'], [$values['ddr 4']->refresh()->value, $values['No']->refresh()->value, $values['No (unbuffered)']->refresh()->value]);

        // Asked to show it again, the bot says what was done and lists what was left.
        $this->ask(['action' => 'values_show']);
        $this->assertSame('Сведено '.Carbon::now()->format('d.m.Y H:i').": написаний 2, значений 2. Осталось как было: 1.\n\n1. ОЗУ · Буферизация: «No (unbuffered)» → «Unbuffered» (2)"
            ."\n\nЧтобы свести и что-то из этого, назовите номера: «примени только 1».", $this->sent()[1]);
        // A bare word is not taken for «the rest too»: it was left out on purpose. Its number says it.
        $again = $this->ask(['action' => 'values_apply'])['problems'][0];
        $this->assertSame(['already_applied', 2, 2, [1], '@operator'], [$again['reason'], $again['joined'], $again['values'], $again['left'], $again['by']]);
        $rest = $this->ask(['action' => 'values_apply', 'only' => '1 – 2']);
        $this->assertSame([1, 2, [2]], [$rest['joined'], $rest['values'], $rest['already_applied']]);
        $this->ask(['action' => 'values_show']);
        $this->assertSame('Сведено '.Carbon::now()->format('d.m.Y H:i').': написаний 3, значений 4.', $this->sent()[2]);
    }

    public function test_a_message_handled_twice_is_answered_with_what_it_did(): void
    {
        $this->memory();
        $asking = $this->message();
        $started = $this->ask(['action' => 'values'], $asking);
        $this->assertSame($started, $this->ask(['action' => 'values'], $asking));
        $this->assertCount(1, $this->sent());

        $word = $this->message();
        $done = $this->ask(['action' => 'values_apply'], $word);
        $this->assertSame($done, $this->ask(['action' => 'values_apply'], $word));

        // The same word in a new message: nothing is written twice, and it is told when it was.
        $again = $this->ask(['action' => 'values_apply']);
        $this->assertSame([false, false, 'already_applied', 3], [$again['ok'], $again['written'], $again['problems'][0]['reason'], $again['problems'][0]['joined']]);
        $this->assertNotNull($again['problems'][0]['applied_at']);
    }

    public function test_what_changed_after_the_list_is_named_in_the_answer(): void
    {
        $values = $this->memory();
        $this->ask(['action' => 'values']);
        $values['ddr 4']->update(['value' => 'DDR3']);

        $done = $this->ask(['action' => 'values_apply']);

        $this->assertSame([true, true, 2, 3], [$done['ok'], $done['written'], $done['joined'], $done['values']]);
        $this->assertSame([['number' => 3, 'category' => 'ОЗУ', 'characteristic' => 'Маркировка', 'from' => 'ddr 4', 'to' => 'DDR4']], $done['changed_since']);
        $this->assertSame('DDR3', $values['ddr 4']->refresh()->value);
    }

    public function test_a_second_pass_is_not_started_and_the_first_one_is_told_about(): void
    {
        Queue::fake();
        $this->memory();
        $this->shelf('gpu', 'marking', ['A', 'B']);
        $this->ask(['action' => 'values']);
        app()->call([Queue::pushed(GoOverCategoryValues::class)->sole(), 'handle']);

        $second = $this->ask(['action' => 'values', 'category' => ['ram']]);

        $this->assertSame([false, false, 'already_running', 1, 2, '@operator'], [$second['ok'], $second['written'], $second['problems'][0]['reason'],
            $second['problems'][0]['done'], $second['problems'][0]['of'], $second['problems'][0]['started_by']]);
        Queue::assertPushed(GoOverCategoryValues::class, 2);

        // A pass that lost its worker says so, and the phrase starts a new one.
        $this->travel(16)->minutes();
        $stopped = $this->ask(['action' => 'values_apply'])['problems'][0];
        $this->assertSame(['stopped', 1, 2], [$stopped['reason'], $stopped['done'], $stopped['of']]);
        $this->assertTrue($this->ask(['action' => 'values', 'category' => ['ram']])['started']);
    }

    public function test_a_category_that_could_not_be_gone_over_is_named_with_what_happened(): void
    {
        $this->memory();
        $this->shelf('gpu', 'marking', ['A', 'B']);
        AttributeValueKeeperAgent::fake(fn (string $prompt) => str_contains($prompt, '(gpu)') ? throw new RuntimeException('provider down') : ['verdicts' => []])->preventStrayPrompts();
        $gpu = app(ValuesPass::class);

        $this->ask(['action' => 'values']);

        $failed = $gpu->failures($gpu->last());
        $this->assertStringEndsWith(': модель не ответила (provider down)', $failed[0]);
        $this->assertSame("Просмотрено категорий: 1. Можно свести написаний: 1, значений: 1.\nРазница только в пробелах, регистре и знаках.\nНе просмотрено — {$failed[0]}."
            ."\n\n1. ОЗУ · Маркировка: «ddr 4» → «DDR4» (1)\n\nПока ничего не изменено: скажите «примени», и сведу.", $this->sent()[0]);

        // Nobody answered at all: that is not «nothing to join».
        $this->ask(['action' => 'values', 'category' => ['gpu']]);
        $this->assertSame("Значения не просмотрены, ничего не изменено.\nНе просмотрено — {$failed[0]}.\n\nМожно попросить ещё раз.", $this->sent()[1]);
        $refused = $this->ask(['action' => 'values_apply'])['problems'][0];
        $this->assertSame(['nothing_to_join', $failed], [$refused['reason'], $refused['not_looked_at']]);
    }

    public function test_only_who_may_run_the_audit_may_ask_for_it_and_gets_the_list(): void
    {
        $values = $this->memory();
        $stranger = $this->message(['telegram_user_id' => '777']);
        foreach (['audit', 'values', 'values_show', 'values_apply'] as $action) {
            $this->assertFalse($this->ask(['action' => $action], $stranger)['ok']);
        }
        $this->assertSame([0, []], [AiOperation::query()->count(), $this->sent()]);

        // Whoever lost the access while the pass was going is not written to.
        Queue::fake();
        $this->ask(['action' => 'values']);
        config(['services.telegram.allowed_user_ids' => ['777']]);
        app()->call([Queue::pushed(GoOverCategoryValues::class)->sole(), 'handle']);
        $this->assertSame(['completed', []], [app(ValuesPass::class)->last()->status, $this->sent()]);
        $this->assertSame('ddr 4', $values['ddr 4']->refresh()->value);
    }

    public function test_a_list_telegram_did_not_take_is_kept_and_sent_when_asked_for(): void
    {
        $this->memory();
        $this->telegramIsDown = true;

        $this->ask(['action' => 'values']);

        // The pass is over and nothing of it is lost, but no word can agree to a list nobody has read.
        $this->assertSame('completed', app(ValuesPass::class)->last()->status);
        $this->assertFalse($this->ask(['action' => 'values_show'])['ok']);
        $this->telegramIsDown = false;
        $this->assertSame('not_shown', $this->ask(['action' => 'values_apply'])['problems'][0]['reason']);
        $this->assertTrue($this->ask(['action' => 'values_show'])['sent']);
        $this->assertSame(3, $this->ask(['action' => 'values_apply'])['joined']);
    }

    public function test_the_assistant_is_told_which_words_mean_the_values_and_which_the_audit(): void
    {
        $instructions = Str::squish((string) (new ServerAssistantAgent($this->message()))->instructions());
        foreach (['сведи значения', 'наведи порядок в значениях', 'в фильтре одно и то же написано по-разному', 'много способов написать одно и то же', 'примени', 'кроме 3', 'только 1-5'] as $phrase) {
            $this->assertStringContainsString('«'.$phrase.'»', $instructions);
        }
        $this->assertStringContainsString('The audit is about characteristics, their names; this is about the values they hold.', $instructions);

        $tool = new ManageCharacteristicDictionary($this->message());
        $this->assertStringContainsString('the values they hold are another thing: action=values', (string) $tool->description());
        $this->assertStringContainsString('action=values_apply writes what that list showed, without a model', (string) $tool->description());
    }

    /** @return array<string, AttributeValue> a value of each spelling, by the spelling */
    private function memory(): array
    {
        $this->model(fn (string $value): ?string => $value === 'No' ? 'Unbuffered' : null);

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
        $values = [];
        foreach ($spellings as $value) {
            $product = Product::query()->create(['title' => 'X-'.Product::query()->count(), 'category_id' => Category::query()->where('slug', $category)->value('id'),
                'product_type' => 'component', 'status' => 'published', 'is_active' => true]);
            $values[] = AttributeValue::query()->create(['attribute_definition_id' => AttributeDefinition::query()->where('key', $key)->value('id'),
                'product_id' => $product->id, 'value' => $value]);
        }

        return $values;
    }

    /** @param  callable(string): ?string  $says  from a value to the spelling the model chooses for it; null - its own */
    private function model(callable $says): void
    {
        AttributeValueKeeperAgent::fake(fn (string $prompt): array => ['verdicts' => collect(json_decode($prompt, true)['characteristics'])
            ->flatMap(fn (array $asked): array => array_map(fn (string $value): array => ['key' => $asked['key'], 'value' => $value,
                'write_as' => $says($value) ?? $value, 'reason' => 'The same fact.'], $asked['candidates']))->all()])->preventStrayPrompts();
    }

    private function nobodyIsAsked(): void
    {
        AttributeValueKeeperAgent::fake(fn () => throw new RuntimeException('must not be asked'))->preventStrayPrompts();
    }

    /** @param  array<string, string>  $from */
    private function message(array $from = []): TelegramUpdate
    {
        return TelegramUpdate::query()->create(['update_id' => 990000 + ++$this->updates, 'chat_id' => '98765', 'telegram_user_id' => '12345', 'username' => 'operator',
            'text' => '…', 'payload' => [], 'status' => 'processing', ...$from]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function ask(array $input, ?TelegramUpdate $message = null): array
    {
        return json_decode((string) (new ManageCharacteristicDictionary($message ?? $this->message()))->handle(new Request($input)), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<string> what the chat was sent, in order */
    private function sent(): array
    {
        return Http::recorded(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === '98765')
            ->map(fn (array $pair): string => $pair[0]['text'])->values()->all();
    }
}
