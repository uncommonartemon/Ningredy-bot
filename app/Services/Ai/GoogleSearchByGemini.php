<?php

namespace App\Services\Ai;

use App\Models\AiRun;
use App\Services\Products\ProductSourcePriority;
use App\Services\ProductSearch\Catalogs\ReferenceSites;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Providers\GeminiProvider;
use Laravel\Ai\Providers\Tools\WebSearch;
use Throwable;

/**
 * One Google search, run by Gemini with Grounding with Google Search
 * (decision of 2026-11-27). Gemini only searches: it gets a query and the
 * pages Google found come back; deciding what to search, reading the pages
 * and judging the product stay with the OpenAI agent that called it.
 *
 * Request and answer follow the Gemini API reference (generateContent with
 * tools.googleSearch; candidates[].groundingMetadata with webSearchQueries,
 * groundingChunks[].web {uri, title} and groundingSupports[] {segment.text,
 * groundingChunkIndices}; usageMetadata), sent through laravel/ai's Gemini
 * gateway. Every call is an ai_runs row with its tokens and its grounding
 * charge, so the search budget and the cost journal see it.
 *
 * Google's Gemini API Additional Terms (Grounding with Google Search, Use
 * Restrictions; effective 2026-03-23) set conditions on showing grounded
 * results with their Search Suggestions to the end user and on using their
 * links for crawling. Whether this backend use fits them is settled by the
 * operator before a key is entered, not by this code.
 */
class GoogleSearchByGemini
{
    /**
     * Room for the lines about the pages after the model's own thinking, which counts in this limit (Gemini API, «Thinking»).
     * With 2,048 half of the searches were cut: about 1,960 tokens of thinking left no room to name the pages, or the search
     * was not run at all. Only what is used is billed, and the whole of it still fits the time of a call.
     */
    private const int MOST_TOKENS = 6144;

    /** A second ask is worth starting while this many seconds of the call are left: a search takes 13 on average. */
    private const int SECOND_ASK_SECONDS = 15;

    public function __construct(
        private readonly AiSettings $settings,
        private readonly AiModelCatalog $models,
        private readonly GroundingLinkResolver $links,
    ) {}

    /**
     * One query. When Gemini answers without searching, it is asked once more, in the time that is left.
     *
     * @return array{query: string, google_queries: list<string>, results: list<array{url: string, title: string, snippet: string, reachable: bool, status: ?int}>, dropped: list<array{link: string, reason: string}>, ai_run_id: int}
     *
     * @throws GoogleSearchUnavailable with the real cause as its message
     */
    public function search(string $query, ?int $telegramUpdateId = null, string $stage = 'product_research', ?int $timeout = null): array
    {
        $key = $this->settings->geminiApiKeyInUse();
        if ($key === null) {
            throw new GoogleSearchUnavailable('ключ Gemini не задан');
        }
        $timeout = max(10, min($timeout ?? PHP_INT_MAX, (int) config('services.google_search.timeout', 45)));
        $started = microtime(true);
        try {
            return $this->once($key, $query, $telegramUpdateId, $stage, $timeout, false);
        } catch (GoogleSearchUnanswered $unanswered) {
            $left = $timeout - (int) ceil(microtime(true) - $started);
            throw_if($unanswered->searched || $left < self::SECOND_ASK_SECONDS, $unanswered);

            return $this->once($key, $query, $telegramUpdateId, $stage, $left, true);
        }
    }

    /**
     * @param  bool  $again  whether the same query was answered without a search a moment ago
     * @return array<string, mixed> as `search()` returns it
     */
    private function once(string $key, string $query, ?int $telegramUpdateId, string $stage, int $timeout, bool $again): array
    {
        $model = $this->settings->googleSearchModel();
        $run = AiRun::query()->create([
            'telegram_update_id' => $telegramUpdateId, 'provider' => 'gemini', 'model' => $model, 'status' => 'running',
            'prompt' => $query, 'activity' => ['stage' => 'google_search', 'for_stage' => $stage], 'started_at' => now(),
        ]);

        try {
            $data = $this->ask($key, $model, $query, $timeout, $again);
        } catch (Throwable $exception) {
            $cause = self::causeOf($exception);
            if ($again && $exception instanceof ConnectionException) {
                // The service answered a moment ago; this ask only had less time.
                $this->unanswered($run, $cause);
            }
            $run->update(['status' => 'failed', 'error' => $cause, 'completed_at' => now()]);

            throw new GoogleSearchUnavailable($cause, $exception);
        }

        $candidate = is_array($data['candidates'][0] ?? null) ? $data['candidates'][0] : [];
        $metadata = is_array($candidate['groundingMetadata'] ?? null) ? $candidate['groundingMetadata'] : [];
        $googleQueries = array_values(array_filter((array) ($metadata['webSearchQueries'] ?? []), fn (mixed $item): bool => is_string($item) && $item !== ''));
        // Keys stay the chunk indices: groundingSupports point at chunks by index.
        $chunks = array_slice(array_filter((array) ($metadata['groundingChunks'] ?? []),
            fn (mixed $chunk): bool => is_string($chunk['web']['uri'] ?? null) && $chunk['web']['uri'] !== ''), 0, max(1, (int) config('services.google_search.max_results', 10)), true);
        $run->update(['usage' => $this->usage($data, $model, $googleQueries, $chunks !== [])]);

        if ($candidate === [] || ($chunks === [] && $googleQueries === [])) {
            $reason = (string) ($candidate['finishReason'] ?? $data['promptFeedback']['blockReason'] ?? '');
            $cause = $candidate === []
                ? 'Gemini вернул пустой ответ'.($reason !== '' ? ' ('.$reason.')' : '')
                : 'Gemini ответил, не выполнив поиск в Google'.($reason !== '' && $reason !== 'STOP' ? ' ('.$reason.')' : '');
            $this->unanswered($run, $cause);
        }

        $found = $this->results($chunks, (array) ($metadata['groundingSupports'] ?? []));
        if ($chunks !== [] && $found['results'] === [] && $found['unopened'] === count($chunks)) {
            $cause = 'ни одна из '.count($chunks).' ссылок, которые вернул Google, не открылась с сервера: '
                .implode('; ', array_unique(array_column($found['dropped'], 'reason')));
            $run->fill(['response' => $found]);
            $this->unanswered($run, $cause, searched: true);
        }

        $run->update(['status' => 'completed', 'completed_at' => now(), 'response' => [
            'google_queries' => $googleQueries, 'results' => $found['results'], 'dropped' => $found['dropped'],
        ]]);

        return ['query' => $query, 'google_queries' => $googleQueries, 'results' => $found['results'],
            'dropped' => $found['dropped'], 'ai_run_id' => $run->id];
    }

    /** The run is failed, and said to be one query's failure: the health of the search is not judged by it. */
    private function unanswered(AiRun $run, string $cause, bool $searched = false): never
    {
        $run->update(['status' => 'failed', 'error' => mb_substr($cause, 0, 1000), 'completed_at' => now(),
            'activity' => [...(array) $run->activity, 'unanswered' => true]]);

        throw new GoogleSearchUnanswered($cause, $searched);
    }

    /** @return array<string, mixed> */
    private function ask(string $key, string $model, string $query, int $timeout, bool $again): array
    {
        $gateway = new GroundedGeminiGateway(app(Dispatcher::class));
        $provider = new GeminiProvider($gateway, [...(array) config('ai.providers.gemini', []), 'driver' => 'gemini', 'name' => 'gemini', 'key' => $key], app(Dispatcher::class));
        $country = $this->settings->productSearchCountry();
        $prompt = 'Query: '.$query.($country === null ? '' : "\nThe searcher is in country {$country}: a hint for local results, not a filter.")
            .($again ? "\nThe last answer to this query came without a search. Run the Google search first, then write; an answer from memory is of no use." : '');

        for ($attempt = 0; ; $attempt++) {
            try {
                $gateway->generateTextStep($provider, $model, self::INSTRUCTIONS, [new UserMessage($prompt)], [new WebSearch], null,
                    new TextGenerationOptions(maxTokens: self::MOST_TOKENS), $timeout, new StepContext(stepNumber: 0, isFinalStep: true));

                return $gateway->lastResponse();
            } catch (ProviderOverloadedException|ConnectionException $exception) {
                // One more try for a busy service or a dropped connection; a refusal (key,
                // quota, model) is the same on the second try and is not repeated.
                if ($attempt >= 1) {
                    throw $exception;
                }
                usleep(500_000);
            }
        }
    }

    private const string INSTRUCTIONS = <<<'PROMPT'
        You run Google searches for a product-research program and report the result pages.
        Search Google with the query exactly as given; search again with a variant only when the first search
        returned nothing. Then write one line per result page: the page's own title, then what the page shows
        about the query - product name, model and part codes as the page writes them. Do not rank, recommend or
        judge the pages, add nothing from memory, and leave out pages unrelated to the query.
        PROMPT;

    /**
     * @param  array<int, array<string, mixed>>  $chunks
     * @param  array<int, mixed>  $supports
     * @return array{results: list<array{url: string, title: string, snippet: string, reachable: bool, status: ?int}>, dropped: list<array{link: string, reason: string}>, unopened: int}
     */
    private function results(array $chunks, array $supports): array
    {
        // The sentences of Gemini's answer each page supports: the reason the page is a result.
        $sentences = [];
        foreach ($supports as $support) {
            $text = trim((string) ($support['segment']['text'] ?? ''));
            foreach ((array) ($support['groundingChunkIndices'] ?? []) as $index) {
                if ($text !== '' && is_int($index)) {
                    $sentences[$index][$text] = true;
                }
            }
        }
        $resolved = $this->links->resolve(array_map(fn (array $chunk): string => $chunk['web']['uri'], $chunks));
        $priority = app(ProductSourcePriority::class);
        $personOnly = app(ReferenceSites::class);
        $results = [];
        $dropped = [];
        $unopened = 0;
        foreach ($chunks as $index => $chunk) {
            $link = $resolved[$index] ?? ['url' => null, 'reachable' => false, 'status' => null, 'reason' => 'not resolved'];
            $url = $link['url'];
            $reason = match (true) {
                $url === null => $link['reason'] ?? 'not resolved',
                $priority->isBlockedUrl($url) => 'the operator blocked this site',
                $personOnly->personOnlyHosts([['url' => $url]]) !== [] => 'only a person opens this site',
                default => null,
            };
            if ($reason !== null) {
                $unopened += $url === null ? 1 : 0;
                $dropped[] = ['link' => (string) $chunk['web']['uri'], 'reason' => $reason];

                continue;
            }
            $snippet = mb_substr(implode(' ', array_keys($sentences[$index] ?? [])), 0, 400);
            if (isset($results[$url])) {
                $results[$url]['snippet'] = mb_substr(trim($results[$url]['snippet'].' '.$snippet), 0, 400);

                continue;
            }
            $results[$url] = ['url' => $url, 'title' => mb_substr(trim((string) ($chunk['web']['title'] ?? '')), 0, 300),
                'snippet' => $snippet, 'reachable' => $link['reachable'], 'status' => $link['status']];
        }

        return ['results' => array_values($results), 'dropped' => $dropped, 'unopened' => $unopened];
    }

    /**
     * Usage in the provider's own totals (AiUsageReporter subtracts the cached part):
     * the prompt with the tool-use prompt the search added, output with the thinking
     * tokens Google bills as output, and the grounding charge in its billing unit -
     * each query the model ran for Gemini 3 and newer, the grounded prompt for 2.5.
     *
     * @param  list<string>  $googleQueries
     * @return array<string, int>
     */
    private function usage(array $data, string $model, array $googleQueries, bool $grounded): array
    {
        $meta = is_array($data['usageMetadata'] ?? null) ? $data['usageMetadata'] : [];
        $count = fn (string $key): int => max(0, (int) ($meta[$key] ?? 0));
        $searched = $googleQueries !== [] || $grounded;
        $unit = (string) ($this->models->pricing('gemini', $model)['search_unit'] ?? 'query');

        return [
            'input_tokens' => $count('promptTokenCount') + $count('toolUsePromptTokenCount'),
            'cached_input_tokens' => $count('cachedContentTokenCount'),
            'output_tokens' => $count('candidatesTokenCount') + $count('thoughtsTokenCount'),
            'reasoning_tokens' => $count('thoughtsTokenCount'),
            'grounded_searches' => ! $searched ? 0 : ($unit === 'prompt' ? 1 : max(1, count($googleQueries))),
        ];
    }

    /** The real reason in plain words, with Google's own message; never the key. */
    public static function causeOf(Throwable $exception): string
    {
        $request = null;
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof RequestException) {
                $request = $cause;
                break;
            }
        }
        if ($request !== null) {
            $status = $request->response->status();
            $google = trim((string) $request->response->json('error.status', '').' '.(string) $request->response->json('error.message', ''));
            $what = match (true) {
                $status === 429 => 'квота или лимит запросов Gemini исчерпаны',
                $status === 400 && str_contains($google, 'API_KEY') => 'ключ Gemini не принят',
                in_array($status, [401, 403], true) => 'ключ Gemini не имеет доступа',
                $status === 404 => 'модель Gemini не найдена',
                $status >= 500 => 'сервис Gemini недоступен',
                default => 'Gemini отказал',
            };

            return mb_substr($what.' (HTTP '.$status.($google !== '' ? ': '.$google : '').')', 0, 1000);
        }

        return mb_substr(match (true) {
            $exception instanceof RateLimitedException => 'квота или лимит запросов Gemini исчерпаны',
            $exception instanceof ConnectionException => 'Gemini не ответил: '.$exception->getMessage(),
            default => 'Gemini: '.$exception->getMessage(),
        }, 0, 1000);
    }
}
