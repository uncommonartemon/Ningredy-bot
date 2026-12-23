<?php

namespace Tests\Feature;

use App\Ai\Agents\ProductResearchAgent;
use App\Ai\Tools\SearchGoogle;
use App\Models\AiRun;
use App\Models\ProductSourceAttempt;
use App\Models\TelegramUpdate;
use App\Services\Ai\ActivityAwareOpenAiGateway;
use App\Services\Ai\GoogleSearchUnavailable;
use App\Services\Ai\StreamingProductResearch;
use App\Services\Ai\WebSearchTools;
use App\Services\Products\PublicProductUrl;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Tools\Request;
use Mockery;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * The research asks for several Google searches in one step, up to eleven, and they ran one after another: 63 seconds of an
 * answer on average, 38 of them spent only on waiting in line (50 answers of December 2026).
 */
class SearchesOfOneStepRunTogetherTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> what Google was asked, in the order the requests left */
    private array $asked = [];

    /** @var list<array{string, Promise}> the queries whose answers Google holds */
    private array $waiting = [];

    private TelegramUpdate $update;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.providers.gemini.key' => 'test-gemini-key-not-real-0000', 'ai.providers.openai.key' => 'test-key', 'services.telegram.bot_token' => '']);
        $this->update = TelegramUpdate::query()->create(['update_id' => 1, 'telegram_user_id' => '111', 'chat_id' => '222', 'message_id' => 1,
            'text' => 'найди 21M7002LCK', 'payload' => [], 'status' => 'processing']);
        // Every host resolves to a public documentation address; nothing leaves the test.
        $this->app->instance(PublicProductUrl::class, new class extends PublicProductUrl
        {
            protected function lookup(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    public function test_no_search_waits_for_another_one_of_its_step(): void
    {
        $this->google(fn (): array => []);
        // Google answers nobody until all three have asked: in line, the first would wait for ever. A fake answers at once
        // and cannot hold anybody, so the answers are held before it.
        Http::globalMiddleware(fn (callable $next): callable => function (RequestInterface $request, array $options) use ($next): PromiseInterface {
            if (! str_contains((string) $request->getUri(), ':generateContent')) {
                return $next($request, $options);
            }
            $this->waiting[] = [self::queryOf(json_decode((string) $request->getBody(), true)), $promise = new Promise];
            foreach (count($this->waiting) === 3 ? $this->waiting : [] as [$query, $answer]) {
                $answer->resolve(Factory::psr7Response($this->pages($query)));
            }

            return $promise;
        });

        $results = $this->step(['E14 Gen 6', '21M7002LCK', '0198153211487']);

        $this->assertSame(['https://shop.example/E14-Gen-6', 'https://shop.example/21M7002LCK', 'https://shop.example/0198153211487'],
            array_map(fn (array $result): string => $result['results'][0]['url'], $results), 'each call has the pages of its own query');
        $this->assertSame([11, 10, 9], array_column($results, 'searches_left'));
        $this->assertSame(['E14 Gen 6', '21M7002LCK', '0198153211487'], ProductSourceAttempt::query()->where('actor', WebSearchTools::ACTOR)->orderBy('id')->get()->pluck('input.query')->all());
        $this->assertSame([3, 3, 3], AiRun::query()->where('provider', 'gemini')->get()->pluck('activity.together')->all());
    }

    public function test_the_limit_counts_every_call_and_the_same_query_is_paid_for_once(): void
    {
        $this->google(fn (string $query): array => $this->pages($query));
        $tool = new SearchGoogle($this->update->id, 'product_research', 3);

        $results = $this->together($tool, ['21M7002LCK', '21M7002LCK', 'E14', 'one too many']);

        $this->assertSame([true, true, true, false], array_column($results, 'ok'));
        $this->assertStringContainsString('limit of 3 Google searches', $results[3]['error']);
        $this->assertSame(['21M7002LCK', 'E14'], $this->asked);
    }

    public function test_a_call_lost_among_answered_ones_is_the_failure_of_its_query_alone(): void
    {
        $this->google(fn (string $query): array => $query === 'E14' ? throw new ConnectionException('cURL error 28: Operation timed out') : $this->pages($query));

        $results = $this->together(new SearchGoogle($this->update->id, 'product_research', 10), ['E14', '21M7002LCK']);

        $this->assertSame([false, true], array_column($results, 'ok'));
        $this->assertStringContainsString('search again with other words', $results[0]['error']);
        $this->assertTrue(app(WebSearchTools::class)->delegated($this->update->id), 'the request keeps Google');
    }

    public function test_a_query_refused_for_too_many_at_a_time_is_asked_alone(): void
    {
        $this->google(fn (string $query): mixed => count($this->asked) === 2 ? Http::response(['error' => ['status' => 'RESOURCE_EXHAUSTED']], 429) : $this->pages($query));

        $results = $this->together(new SearchGoogle($this->update->id, 'product_research', 10), ['E14', '21M7002LCK']);

        $this->assertSame([true, true], array_column($results, 'ok'));
        $this->assertSame(['E14', '21M7002LCK', '21M7002LCK'], $this->asked);
    }

    public function test_a_refused_key_is_not_tried_by_the_queries_still_waiting(): void
    {
        $this->google(fn (): mixed => Http::response(['error' => ['status' => 'PERMISSION_DENIED']], 403));
        $queries = array_map(fn (int $number): string => 'query '.$number, range(1, 9));

        try {
            $this->together(new SearchGoogle($this->update->id, 'product_research', 12), $queries);
            $this->fail('A refused key is no search at all.');
        } catch (GoogleSearchUnavailable) {
            $this->assertCount(6, $this->asked);
            $this->assertFalse(app(WebSearchTools::class)->delegated($this->update->id), 'the request goes on with the other search');
        }
    }

    /** @param callable(string): mixed $answer what Google says to a query */
    private function google(callable $answer): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => function (HttpRequest $request) use ($answer) {
                $this->asked[] = $query = self::queryOf($request->data());

                return $answer($query);
            },
            'vertexaisearch.cloud.google.com/*' => fn (HttpRequest $request) => Http::response('', 302, ['Location' => 'https://shop.example/'.basename($request->url())]),
            'shop.example/*' => Http::response('<html><body>A page.</body></html>'),
        ]);
    }

    /** @param array<string, mixed> $body */
    private static function queryOf(array $body): string
    {
        return trim(substr((string) strtok((string) $body['contents'][0]['parts'][0]['text'], "\n"), strlen('Query: ')));
    }

    /** @return array<string, mixed> an answer of Gemini with one page, named after the query */
    private function pages(string $query): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => 'A shop sells it.']]], 'finishReason' => 'STOP', 'groundingMetadata' => ['webSearchQueries' => [$query],
            'groundingChunks' => [['web' => ['uri' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/'.str_replace(' ', '-', $query), 'title' => 'shop.example']]]]]]];
    }

    /**
     * @param  list<string>  $queries
     * @return list<array<string, mixed>>
     */
    private function together(SearchGoogle $tool, array $queries): array
    {
        $requests = array_map(fn (string $query): Request => new Request(['query' => $query]), $queries);
        $tool->prepare($requests);

        return array_map(fn (Request $request): array => json_decode((string) $tool->handle($request), true), $requests);
    }

    /**
     * One step of the research that asks for these searches, through the loop the bot runs.
     *
     * @param  list<string>  $queries
     * @return list<array<string, mixed>>
     */
    private function step(array $queries): array
    {
        $seen = [];
        $gateway = Mockery::mock(ActivityAwareOpenAiGateway::class);
        $gateway->shouldReceive('researchEvidence')->andReturn([]);
        $gateway->shouldReceive('generateStreamStep')->twice()->andReturnUsing(function (...$arguments) use (&$seen, $queries): \Generator {
            $seen[] = $arguments[4];
            $calls = count($seen) > 1 ? [] : array_map(fn (string $query, int $index): ToolCall => new ToolCall('fc_'.$index, 'SearchGoogle', ['query' => $query], 'call_'.$index), $queries, array_keys($queries));

            return (function () use ($calls): \Generator {
                yield from [];

                return new StepResponse(text: $calls === [] ? '{"status":"not_found"}' : '', toolCalls: $calls,
                    finishReason: $calls === [] ? FinishReason::Stop : FinishReason::ToolCalls, usage: new Usage(10, 1), meta: new Meta('openai', 'gpt-5-mini'));
            })();
        });

        (new StreamingProductResearch(fn (int $idle): ActivityAwareOpenAiGateway => $gateway))
            ->prompt(new ProductResearchAgent($this->update->id), '21M7002LCK', 'openai', 'gpt-5-mini', 900, 90);

        return collect($seen[1])->first(fn (object $message): bool => $message instanceof ToolResultMessage)->toolResults
            ->map(fn (ToolResult $result): array => json_decode((string) $result->result, true))->all();
    }
}
