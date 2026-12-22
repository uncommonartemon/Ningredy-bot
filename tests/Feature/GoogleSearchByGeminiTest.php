<?php

namespace Tests\Feature;

use App\Ai\Agents\ProductFormAssistantAgent;
use App\Ai\Agents\ProductImageDiscoveryAgent;
use App\Ai\Agents\ProductResearchAgent;
use App\Ai\Agents\ProductTextEvidenceAgent;
use App\Ai\Tools\ManageSearchSettings;
use App\Ai\Tools\ReadWebPage;
use App\Ai\Tools\SearchGoogle;
use App\Filament\Pages\AiSettingsPage;
use App\Models\AiRun;
use App\Models\AppSetting;
use App\Models\ProductSourceAttempt;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Ai\ActivityAwareOpenAiGateway;
use App\Services\Ai\AiSettings;
use App\Services\Ai\AiUsageReporter;
use App\Services\Ai\GoogleSearchByGemini;
use App\Services\Ai\GoogleSearchUnanswered;
use App\Services\Ai\GoogleSearchUnavailable;
use App\Services\Ai\StreamingProductResearch;
use App\Services\Ai\WebSearchTools;
use App\Services\BotHealth;
use App\Services\Products\PublicProductUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Providers\Tools\WebSearch;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Streaming\Events\ToolResult;
use Laravel\Ai\Tools\Request;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * Decision of 2026-11-27: Google searches of the product pipeline are run by
 * Gemini, everything else stays with OpenAI. These tests fake every answer
 * (Gemini's in the documented grounding shape); they prove the wiring, not
 * what a real model does with the tools.
 */
class GoogleSearchByGeminiTest extends TestCase
{
    use RefreshDatabase;

    private const string FAKE_KEY = 'test-gemini-key-not-real-0000';

    protected function setUp(): void
    {
        parent::setUp();
        // Every host resolves to a public documentation address; nothing leaves the test.
        $this->app->instance(PublicProductUrl::class, new class extends PublicProductUrl
        {
            protected function lookup(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    public function test_the_switch_is_on_by_default_and_without_a_key_the_search_stays_with_openai(): void
    {
        $settings = app(AiSettings::class);

        $this->assertTrue($settings->googleSearchByGemini());
        $this->assertNull($settings->geminiApiKeySource());
        $this->assertSame('openai', $settings->providerFor('google_search'));
        $this->assertSame('gemini-3.5-flash-lite', $settings->googleSearchModel());

        config(['ai.providers.gemini.key' => self::FAKE_KEY]);
        $this->assertSame('env', $settings->geminiApiKeySource());
        $this->assertSame('gemini', $settings->providerFor('google_search'));
        $this->assertSame('gemini-3.5-flash-lite', $settings->modelFor('google_search'));

        $settings->saveGoogleSearchByGemini(false);
        $this->assertSame('openai', $settings->providerFor('google_search'), 'off means OpenAI whatever the key');
        // Every other role stays OpenAI's.
        $this->assertSame('openai', $settings->providerFor('product_research'));
    }

    public function test_a_stored_key_is_encrypted_never_shown_and_wins_over_the_environment(): void
    {
        config(['ai.providers.gemini.key' => 'env-key-not-real']);
        $settings = app(AiSettings::class);
        $settings->saveGeminiApiKey(self::FAKE_KEY);

        $stored = (string) AppSetting::valueFor('ai.gemini_api_key');
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString(self::FAKE_KEY, $stored);
        $this->assertSame(self::FAKE_KEY, $settings->geminiApiKeyInUse());
        $this->assertSame('admin', $settings->geminiApiKeySource());

        $settings->saveGoogleSearchModel('not-a-gemini-model');
        $this->assertSame('gemini-3.5-flash-lite', $settings->googleSearchModel());
        $settings->saveGoogleSearchModel('gemini-2.5-flash-lite');
        $this->assertSame('gemini-2.5-flash-lite', $settings->googleSearchModel());
    }

    public function test_the_admin_page_says_plainly_that_without_a_key_openai_still_searches_and_saves_the_key_without_showing_it(): void
    {
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));

        Livewire::test(AiSettingsPage::class)
            ->assertSet('data.google_search_by_gemini', true)
            ->assertSee('Ключа Gemini нет, поэтому поиск идёт по-прежнему, встроенным веб-поиском OpenAI.')
            ->set('data.gemini_api_key', self::FAKE_KEY)
            ->set('data.google_search_model', 'gemini-3.1-flash-lite')
            ->call('save')
            ->assertHasNoErrors();

        $settings = app(AiSettings::class);
        $this->assertSame(self::FAKE_KEY, $settings->geminiApiKey());
        $this->assertSame('gemini-3.1-flash-lite', $settings->googleSearchModel());
        $this->assertSame('gemini', $settings->providerFor('google_search'));

        Livewire::test(AiSettingsPage::class)
            ->assertSet('data.gemini_api_key', null)
            ->assertDontSee(self::FAKE_KEY)
            ->assertSee('Сейчас используется ключ Gemini, сохранённый в базе.')
            ->set('data.google_search_by_gemini', false)
            ->assertSee('Выключено: поиск товара ищет встроенным веб-поиском OpenAI, как раньше.')
            ->call('save');

        $this->assertFalse(app(AiSettings::class)->googleSearchByGemini());
    }

    public function test_the_research_agents_get_google_and_a_page_reader_only_when_gemini_searches(): void
    {
        $update = $this->update();
        app(AiSettings::class)->saveProductSearchCountry('cz');

        // On, but no key: OpenAI's own web search, as before.
        $this->assertWebSearchOnly(new ProductResearchAgent($update->id));

        // On with a key: Google through Gemini, and the instructions say how to use it.
        config(['ai.providers.gemini.key' => self::FAKE_KEY]);
        foreach ([new ProductResearchAgent($update->id), new ProductTextEvidenceAgent($update->id), new ProductImageDiscoveryAgent($update->id)] as $agent) {
            $tools = collect($agent->tools());
            $this->assertSame([SearchGoogle::class, ReadWebPage::class], $tools->map(fn (object $tool): string => $tool::class)->all(), $agent::class);
            $this->assertStringContainsString('SearchGoogle runs one Google', (string) $agent->instructions());
        }
        $this->assertStringContainsString('copy every source_excerpt from text ReadWebPage returned', (string) (new ProductResearchAgent($update->id))->instructions());
        $this->assertStringContainsString('the server reads the galleries itself', (string) (new ProductImageDiscoveryAgent($update->id))->instructions());

        // The admin's form assistant keeps OpenAI's own search: it is not the product pipeline.
        $this->assertInstanceOf(WebSearch::class, collect((new ProductFormAssistantAgent('chat'))->tools())->first());

        // Off: OpenAI's own web search, whatever the key.
        app(AiSettings::class)->saveGoogleSearchByGemini(false);
        $this->assertWebSearchOnly(new ProductResearchAgent($update->id));
    }

    public function test_one_search_returns_the_real_pages_from_a_documented_grounding_answer(): void
    {
        $update = $this->update();
        config(['ai.providers.gemini.key' => self::FAKE_KEY]);
        $this->fakeGoogle();

        $found = app(GoogleSearchByGemini::class)->search('21M7002LCK', $update->id);

        // Redirect links resolved on the server; a link that does not open is left out with its reason.
        $this->assertSame(['https://shop-one.example/p/e14', 'https://shop-two.example/e14'], array_column($found['results'], 'url'));
        $this->assertSame('Shop One lists the ThinkPad E14 Gen 6 21M7002LCK with 16 GB RAM.', $found['results'][0]['snippet']);
        $this->assertTrue($found['results'][0]['reachable']);
        $this->assertFalse($found['results'][1]['reachable'], 'the shop refused the server, the page still exists');
        $this->assertSame(403, $found['results'][1]['status']);
        $this->assertCount(1, $found['dropped']);
        $this->assertSame('HTTP 404', $found['dropped'][0]['reason']);
        $this->assertSame(['21M7002LCK', 'ThinkPad E14 Gen 6 21M7002LCK'], $found['google_queries']);

        Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), 'models/gemini-3.5-flash-lite:generateContent')
            && $request->header('x-goog-api-key') === [self::FAKE_KEY]
            && array_key_exists('google_search', $request->data()['tools'][0] ?? [])
            && str_contains((string) ($request->data()['contents'][0]['parts'][0]['text'] ?? ''), '21M7002LCK'));

        // The cost row: tokens as Google counts them plus the grounding charge, inside the request's spend.
        $run = AiRun::query()->where('provider', 'gemini')->sole();
        $this->assertSame('completed', $run->status);
        $this->assertSame('google_search', $run->activity['stage']);
        $this->assertSame(['input_tokens' => 420, 'cached_input_tokens' => 0, 'output_tokens' => 120, 'reasoning_tokens' => 40, 'grounded_searches' => 2], $run->usage);
        $usage = app(AiUsageReporter::class)->forTelegramUpdate($update->id);
        // 420 x $0.30 + 120 x $2.50 per million, and 2 queries x $14 per thousand.
        $this->assertEqualsWithDelta(0.000126 + 0.0003 + 0.028, $usage['estimated_cost_usd'], 0.0000001);
        $this->assertSame(2, $usage['tokens']['grounded_searches']);
    }

    public function test_a_failed_google_search_is_journaled_and_the_same_answer_is_asked_again_with_openais_search(): void
    {
        $update = $this->update();
        config(['ai.providers.gemini.key' => self::FAKE_KEY, 'ai.providers.openai.key' => 'test-key']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['code' => 429,
            'message' => 'Resource has been exhausted (e.g. check quota).', 'status' => 'RESOURCE_EXHAUSTED']], 429)]);
        $steps = [];
        $gateway = Mockery::mock(ActivityAwareOpenAiGateway::class);
        $gateway->shouldReceive('researchEvidence')->andReturn([]);
        $gateway->shouldReceive('generateStreamStep')->twice()->andReturnUsing(function (...$arguments) use (&$steps) {
            $steps[] = $arguments;

            return count($steps) === 1
                ? $this->step('', [new ToolCall('fc_1', 'SearchGoogle', ['query' => '21M7002LCK'], 'call_1')], FinishReason::ToolCalls, new Usage(100, 10))
                : $this->step('{"status":"not_found"}', [], FinishReason::Stop, new Usage(200, 20));
        });

        $response = (new StreamingProductResearch(fn (int $idle): ActivityAwareOpenAiGateway => $gateway))
            ->prompt(new ProductResearchAgent($update->id), 'ThinkPad E14 21M7002LCK', 'openai', 'gpt-5-mini', 900, 90);

        $this->assertSame('not_found', $response->toArray()['status']);
        // The second ask has OpenAI's own search and its present instructions.
        $this->assertSame([SearchGoogle::class, ReadWebPage::class], array_map(fn (object $tool): string => $tool::class, $steps[0][5]));
        $this->assertInstanceOf(WebSearch::class, $steps[1][5][0]);
        $this->assertCount(1, $steps[1][5]);
        $this->assertStringNotContainsString('SearchGoogle', (string) $steps[1][3]);
        // The abandoned attempt's tokens stay in the usage.
        $this->assertSame(300, $response->usage->promptTokens);
        $this->assertSame(30, $response->usage->completionTokens);

        $fallback = ProductSourceAttempt::query()->where('actor', WebSearchTools::ACTOR)->sole();
        $this->assertSame($update->id, $fallback->telegram_update_id);
        $this->assertSame(WebSearchTools::FALLBACK, $fallback->decision);
        $this->assertStringContainsString('квота или лимит запросов Gemini исчерпаны (HTTP 429: RESOURCE_EXHAUSTED', $fallback->message);
        $this->assertStringContainsString('продолжает встроенный поиск OpenAI', $fallback->message);
        $this->assertSame('failed', AiRun::query()->where('provider', 'gemini')->sole()->status);
        // The rest of this request keeps OpenAI's search; one line per request.
        $this->assertFalse(app(WebSearchTools::class)->delegated($update->id));
        $this->assertInstanceOf(WebSearch::class, collect((new ProductImageDiscoveryAgent($update->id))->tools())->first());
    }

    public function test_the_agent_searches_google_and_gets_the_pages_back_in_its_next_step(): void
    {
        $update = $this->update();
        config(['ai.providers.gemini.key' => self::FAKE_KEY, 'ai.providers.openai.key' => 'test-key']);
        $this->fakeGoogle();
        $steps = [];
        $gateway = Mockery::mock(ActivityAwareOpenAiGateway::class);
        $gateway->shouldReceive('researchEvidence')->andReturn([]);
        $gateway->shouldReceive('generateStreamStep')->twice()->andReturnUsing(function (...$arguments) use (&$steps) {
            $steps[] = $arguments;

            return count($steps) === 1
                ? $this->step('', [new ToolCall('fc_1', 'SearchGoogle', ['query' => '21M7002LCK'], 'call_1')], FinishReason::ToolCalls, new Usage(100, 10))
                : $this->step('{"status":"not_found"}', [], FinishReason::Stop, new Usage(200, 20));
        });
        $events = [];

        $response = (new StreamingProductResearch(fn (int $idle): ActivityAwareOpenAiGateway => $gateway))
            ->prompt(new ProductResearchAgent($update->id), 'ThinkPad E14 21M7002LCK', 'openai', 'gpt-5-mini', 900, 90,
                function ($event) use (&$events): void {
                    $events[] = $event::class;
                });

        $this->assertSame('not_found', $response->toArray()['status']);
        $toolResults = collect($steps[1][4])->first(fn (object $message): bool => $message instanceof ToolResultMessage);
        $result = json_decode((string) $toolResults->toolResults->first()->result, true);
        $this->assertTrue($result['ok']);
        $this->assertSame('https://shop-one.example/p/e14', $result['results'][0]['url']);
        $this->assertSame(300, $response->usage->promptTokens);
        $this->assertContains(ToolResult::class, $events);
        // The search is in the journal with its pages.
        $line = ProductSourceAttempt::query()->where('actor', WebSearchTools::ACTOR)->sole();
        $this->assertSame('results', $line->decision);
        $this->assertSame('21M7002LCK', $line->input['query']);
    }

    public function test_the_search_tool_keeps_to_its_limit_of_calls_in_one_answer(): void
    {
        $update = $this->update();
        config(['ai.providers.gemini.key' => self::FAKE_KEY]);
        $this->fakeGoogle();
        $tool = new SearchGoogle($update->id, 'product_research', 1);

        $this->assertTrue(json_decode((string) $tool->handle(new Request(['query' => '21M7002LCK'])), true)['ok']);
        $over = json_decode((string) $tool->handle(new Request(['query' => 'again'])), true);
        $this->assertFalse($over['ok']);
        $this->assertStringContainsString('limit of 1 Google searches', $over['error']);
    }

    public function test_an_answer_without_a_google_search_is_a_failure_with_its_cause(): void
    {
        $update = $this->update();
        config(['ai.providers.gemini.key' => self::FAKE_KEY]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->notSearched())]);
        try {
            app(GoogleSearchByGemini::class)->search('nothing', $update->id);
            $this->fail('An answer without a Google search must not pass as results.');
        } catch (GoogleSearchUnavailable $unavailable) {
            $this->assertInstanceOf(GoogleSearchUnanswered::class, $unavailable);
            $this->assertSame('Gemini ответил, не выполнив поиск в Google', $unavailable->getMessage());
        }
        // Asked twice, the second time told what went wrong; both are paid for and both are counted.
        $asked = Http::recorded()->map(fn (array $pair): string => (string) $pair[0]->data()['contents'][0]['parts'][0]['text'])->all();
        $this->assertCount(2, $asked);
        $this->assertStringNotContainsString('without a search', $asked[0]);
        $this->assertStringContainsString('Query: nothing', $asked[1]);
        $this->assertStringContainsString('The last answer to this query came without a search', $asked[1]);
        $this->assertSame(['failed', 'failed'], AiRun::query()->where('provider', 'gemini')->pluck('status')->all());
        $this->assertSame(100, app(AiUsageReporter::class)->forTelegramUpdate($update->id)['tokens']['input']);
    }

    /**
     * 85 of 100 product searches lost Google half-way: the model's thinking filled the limit of an answer, nothing was
     * searched, and one such query took the whole request off Google (decision of 2026-12-22).
     */
    public function test_an_answer_has_room_for_the_pages_after_the_thinking(): void
    {
        config(['ai.providers.gemini.key' => self::FAKE_KEY]);
        $this->fakeGoogle();

        app(GoogleSearchByGemini::class)->search('21M7002LCK', $this->update()->id);

        Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), ':generateContent')
            && $request->data()['generationConfig']['maxOutputTokens'] >= 6000);
    }

    public function test_a_query_answered_on_the_second_ask_is_a_search_like_any_other(): void
    {
        $update = $this->update();
        config(['ai.providers.gemini.key' => self::FAKE_KEY]);
        $this->fakeGoogle(before: [$this->notSearched('MAX_TOKENS')]);

        $found = json_decode((string) (new SearchGoogle($update->id, 'product_research', 3))->handle(new Request(['query' => '21M7002LCK'])), true);

        $this->assertTrue($found['ok']);
        $this->assertSame('https://shop-one.example/p/e14', $found['results'][0]['url']);
        $this->assertSame(['Gemini ответил, не выполнив поиск в Google (MAX_TOKENS)', null], AiRun::query()->where('provider', 'gemini')->pluck('error')->all());
        $this->assertSame(['results'], ProductSourceAttempt::query()->where('actor', WebSearchTools::ACTOR)->pluck('decision')->all());
    }

    public function test_one_query_without_an_answer_leaves_the_request_on_google_and_several_do_not(): void
    {
        $update = $this->update();
        config(['ai.providers.gemini.key' => self::FAKE_KEY, 'services.telegram.bot_token' => '']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->notSearched())]);
        $tool = new SearchGoogle($update->id, 'product_research', 10);
        $ask = fn (string $query): array => json_decode((string) $tool->handle(new Request(['query' => $query])), true);

        $first = $ask('"21M7002LCK" -site:shop.example');

        // The agent is told what happened and how to go on; the request keeps Google.
        $this->assertSame([false, 9], [$first['ok'], $first['searches_left']]);
        $this->assertStringContainsString('search again with other words', $first['error']);
        $this->assertTrue(app(WebSearchTools::class)->delegated($update->id));
        $line = ProductSourceAttempt::query()->where('actor', WebSearchTools::ACTOR)->sole();
        $this->assertSame(['failed', 'unanswered'], [$line->status, $line->decision]);
        $this->assertStringContainsString('без результата: Gemini ответил, не выполнив поиск в Google', $line->message);
        // The search is not called broken for it, and the page says how often it happens.
        $this->assertSame('up', $this->googleCheck()['state']);
        $this->assertStringContainsString('попыток без результата: 2', $this->googleCheck()['detail']);

        $ask('21M7002LCK');
        try {
            $ask('ThinkPad E14');
            $this->fail('A third query without an answer is a search that does not work.');
        } catch (GoogleSearchUnavailable) {
            $this->assertFalse(app(WebSearchTools::class)->delegated($update->id));
        }
        $this->assertSame(['unanswered', 'unanswered', WebSearchTools::FALLBACK],
            ProductSourceAttempt::query()->where('actor', WebSearchTools::ACTOR)->orderBy('id')->pluck('decision')->all());
        // Now it is, though every single query was only an unanswered one.
        $this->assertSame('down', $this->googleCheck()['state']);
        $this->assertStringContainsString('не удался: Gemini ответил, не выполнив поиск в Google', $this->googleCheck()['detail']);
    }

    public function test_a_second_ask_cut_by_its_shorter_time_is_still_one_query_without_an_answer(): void
    {
        $update = $this->update();
        config(['ai.providers.gemini.key' => self::FAKE_KEY]);
        $asked = 0;
        Http::fake(['generativelanguage.googleapis.com/*' => function () use (&$asked) {
            return ++$asked === 1 ? Http::response($this->notSearched('MAX_TOKENS'))
                : throw new ConnectionException('cURL error 28: Operation timed out');
        }]);

        $found = json_decode((string) (new SearchGoogle($update->id, 'product_research', 3))->handle(new Request(['query' => '21M7002LCK'])), true);

        $this->assertFalse($found['ok']);
        $this->assertTrue(app(WebSearchTools::class)->delegated($update->id));
    }

    public function test_links_that_do_not_open_are_not_asked_for_again(): void
    {
        $update = $this->update();
        config(['ai.providers.gemini.key' => self::FAKE_KEY]);
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'A page.']]], 'finishReason' => 'STOP',
                'groundingMetadata' => ['webSearchQueries' => ['21M7002LCK'],
                    'groundingChunks' => [['web' => ['uri' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/CCC', 'title' => 'gone.example']]]]]]]),
            'vertexaisearch.cloud.google.com/*' => Http::response('', 404),
        ]);

        $found = json_decode((string) (new SearchGoogle($update->id, 'product_research', 3))->handle(new Request(['query' => '21M7002LCK'])), true);

        $this->assertFalse($found['ok']);
        $this->assertTrue(app(WebSearchTools::class)->delegated($update->id));
        $this->assertSame('ни одна из 1 ссылок, которые вернул Google, не открылась с сервера: HTTP 404', AiRun::query()->where('provider', 'gemini')->sole()->error);
    }

    public function test_the_status_page_names_who_searches_google_and_counts_the_week(): void
    {
        config(['services.telegram.bot_token' => '']);
        $this->assertSame('down', $this->googleCheck()['state']);
        $this->assertStringContainsString('ключа нет, поэтому поиск товара ищет по-прежнему, встроенным веб-поиском OpenAI', $this->googleCheck()['detail']);

        config(['ai.providers.gemini.key' => self::FAKE_KEY]);
        $update = $this->update();
        AiRun::query()->create(['telegram_update_id' => $update->id, 'provider' => 'gemini', 'model' => 'gemini-3.5-flash-lite',
            'status' => 'completed', 'prompt' => 'q', 'started_at' => now(), 'activity' => ['stage' => 'google_search']]);
        app(WebSearchTools::class)->fallBack($update->id, 'product_research', 'q', 'сервис Gemini недоступен (HTTP 503)');
        AiRun::query()->create(['telegram_update_id' => $update->id, 'provider' => 'gemini', 'model' => 'gemini-3.5-flash-lite',
            'status' => 'completed', 'prompt' => 'q', 'started_at' => now(), 'activity' => ['stage' => 'google_search']]);
        $check = $this->googleCheck();
        $this->assertSame('up', $check['state']);
        $this->assertStringContainsString('За 7 дней выполнено поисков: 2; запросов, перешедших на встроенный поиск OpenAI: 1 (последняя причина: сервис Gemini недоступен (HTTP 503))', $check['detail']);

        AiRun::query()->create(['provider' => 'gemini', 'model' => 'gemini-3.5-flash-lite', 'status' => 'failed', 'prompt' => 'q', 'started_at' => now(),
            'error' => 'ключ Gemini не принят (HTTP 400: INVALID_ARGUMENT API_KEY_INVALID)', 'activity' => ['stage' => 'google_search']]);
        $this->assertSame('down', $this->googleCheck()['state']);
        $this->assertStringContainsString('Последний поиск через Gemini не удался: ключ Gemini не принят', $this->googleCheck()['detail']);

        app(AiSettings::class)->saveGoogleSearchByGemini(false);
        $this->assertSame('off', $this->googleCheck()['state']);
    }

    public function test_the_chat_reads_and_changes_the_switch_and_model_but_a_key_is_entered_only_in_the_admin(): void
    {
        $update = $this->update();
        $tool = new ManageSearchSettings($update);

        $shown = json_decode((string) $tool->handle(new Request(['action' => 'show'])), true);
        $this->assertTrue($shown['settings']['google_search_by_gemini']);
        $this->assertSame('gemini-3.5-flash-lite', $shown['settings']['google_search_model']);
        $this->assertSame('not_set', $shown['gemini_api_key_source']);
        $this->assertSame('openai', $shown['google_search_by']);

        // A key typed into the chat would stay in the message log and in the conversation sent to a model.
        $refusedKey = json_decode((string) $tool->handle(new Request(['action' => 'set', 'setting' => 'gemini_api_key', 'value' => self::FAKE_KEY])), true);
        $this->assertFalse($refusedKey['ok']);
        $this->assertNull(app(AiSettings::class)->geminiApiKey());

        // Saved in the admin: show says where it comes from and never returns it.
        app(AiSettings::class)->saveGeminiApiKey(self::FAKE_KEY);
        $shown = (string) $tool->handle(new Request(['action' => 'show']));
        $this->assertStringNotContainsString(self::FAKE_KEY, $shown);
        $this->assertSame('admin', json_decode($shown, true)['gemini_api_key_source']);
        $this->assertSame('gemini', json_decode($shown, true)['google_search_by']);

        $this->assertTrue(json_decode((string) $tool->handle(new Request(['action' => 'set', 'setting' => 'google_search_model', 'value' => 'gemini-2.5-flash-lite'])), true)['ok']);
        $this->assertSame('gemini-2.5-flash-lite', app(AiSettings::class)->googleSearchModel());
        $refused = json_decode((string) $tool->handle(new Request(['action' => 'set', 'setting' => 'google_search_model', 'value' => 'gpt-5.4'])), true);
        $this->assertFalse($refused['ok']);
        $this->assertStringContainsString('Нет такой модели Gemini', $refused['error']);

        $this->assertTrue(json_decode((string) $tool->handle(new Request(['action' => 'set', 'setting' => 'google_search_by_gemini', 'value' => 'false'])), true)['ok']);
        $this->assertSame('openai', app(AiSettings::class)->providerFor('google_search'));
    }

    private function assertWebSearchOnly(ProductResearchAgent $agent): void
    {
        $tools = collect($agent->tools());
        $this->assertCount(1, $tools);
        $this->assertInstanceOf(WebSearch::class, $tools->first());
        $this->assertSame('CZ', $tools->first()->country);
        $this->assertStringNotContainsString('SearchGoogle', (string) $agent->instructions());
    }

    /** @return array<string, mixed> an answer of Gemini that ran no search */
    private function notSearched(string $reason = 'STOP'): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => 'I cannot search.']]], 'finishReason' => $reason]],
            'usageMetadata' => ['promptTokenCount' => 50, 'candidatesTokenCount' => 5]];
    }

    /**
     * A grounded answer shaped like the Gemini API reference documents it, with its redirect links.
     *
     * @param  list<array<string, mixed>>  $before  what Gemini answers first
     */
    private function fakeGoogle(array $before = []): void
    {
        $redirect = 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/';
        $answers = Http::sequence();
        foreach ($before as $answer) {
            $answers->push($answer);
        }
        Http::fake([
            'generativelanguage.googleapis.com/*' => $answers->whenEmpty(Http::response([
                'candidates' => [[
                    'content' => ['role' => 'model', 'parts' => [['text' => "Shop One lists the ThinkPad E14 Gen 6 21M7002LCK with 16 GB RAM.\nShop Two sells the same model 21M7002LCK."]]],
                    'finishReason' => 'STOP',
                    'groundingMetadata' => [
                        'webSearchQueries' => ['21M7002LCK', 'ThinkPad E14 Gen 6 21M7002LCK'],
                        'searchEntryPoint' => ['renderedContent' => '<div class="container">...</div>'],
                        'groundingChunks' => [
                            ['web' => ['uri' => $redirect.'AAA', 'title' => 'shop-one.example']],
                            ['web' => ['uri' => $redirect.'BBB', 'title' => 'shop-two.example']],
                            ['web' => ['uri' => $redirect.'CCC', 'title' => 'gone.example']],
                        ],
                        'groundingSupports' => [
                            ['segment' => ['startIndex' => 0, 'endIndex' => 66, 'text' => 'Shop One lists the ThinkPad E14 Gen 6 21M7002LCK with 16 GB RAM.'],
                                'groundingChunkIndices' => [0], 'confidenceScores' => [0.93]],
                            ['segment' => ['startIndex' => 67, 'endIndex' => 109, 'text' => 'Shop Two sells the same model 21M7002LCK.'],
                                'groundingChunkIndices' => [1, 2], 'confidenceScores' => [0.81, 0.4]],
                        ],
                    ],
                ]],
                'usageMetadata' => ['promptTokenCount' => 120, 'candidatesTokenCount' => 80, 'toolUsePromptTokenCount' => 300,
                    'thoughtsTokenCount' => 40, 'totalTokenCount' => 540],
                'modelVersion' => 'gemini-3.5-flash-lite',
            ])),
            'vertexaisearch.cloud.google.com/grounding-api-redirect/AAA' => Http::response('', 302, ['Location' => 'https://shop-one.example/p/e14']),
            'vertexaisearch.cloud.google.com/grounding-api-redirect/BBB' => Http::response('', 302, ['Location' => 'https://shop-two.example/e14']),
            'vertexaisearch.cloud.google.com/grounding-api-redirect/CCC' => Http::response('', 404),
            'shop-one.example/*' => Http::response('<html><title>ThinkPad E14</title></html>', 200, ['Content-Type' => 'text/html']),
            'shop-two.example/*' => Http::response('Forbidden', 403),
        ]);
    }

    /** @param list<ToolCall> $toolCalls */
    private function step(string $text, array $toolCalls, FinishReason $reason, Usage $usage): \Generator
    {
        return (function () use ($text, $toolCalls, $reason, $usage) {
            yield from [];

            return new StepResponse(text: $text, toolCalls: $toolCalls, finishReason: $reason, usage: $usage, meta: new Meta('openai', 'gpt-5-mini'));
        })();
    }

    /** @return array{key: string, label: string, state: string, detail: string, hint: string} */
    private function googleCheck(): array
    {
        return collect(app(BotHealth::class)->checks())->firstWhere('key', 'google_search');
    }

    private function update(): TelegramUpdate
    {
        return TelegramUpdate::query()->create(['update_id' => random_int(1000, 900000), 'telegram_user_id' => '111', 'chat_id' => '222',
            'message_id' => 1, 'text' => 'найди 21M7002LCK', 'payload' => [], 'status' => 'processing']);
    }
}
