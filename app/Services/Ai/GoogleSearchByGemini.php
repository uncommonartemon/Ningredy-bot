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
use Laravel\Ai\Gateway\TextGenerationOptions;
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
     * One query.
     *
     * @return array{query: string, google_queries: list<string>, results: list<array{url: string, title: string, snippet: string, reachable: bool, status: ?int}>, dropped: list<array{link: string, reason: string}>, ai_run_id: int}
     *
     * @throws GoogleSearchUnavailable with the real cause as its message
     */
    public function search(string $query, ?int $telegramUpdateId = null, string $stage = 'product_research', ?int $timeout = null): array
    {
        $found = $this->searchTogether([$query], $telegramUpdateId, $stage, $timeout)[0];

        return $found instanceof GoogleSearchUnavailable ? throw $found : $found;
    }

    /**
     * Several queries at once, each with its own pages or its own failure (decision of 2026-12-22). The research asks for up to
     * eleven searches in one step; one after another they took a minute of its time, and what they cost is the same.
     * A query Gemini answers without searching is asked once more, in the time that is left.
     *
     * @param  list<string>  $queries
     * @return array<int, array<string, mixed>|GoogleSearchUnavailable> in the order of the queries, each as `search()` returns it
     */
    public function searchTogether(array $queries, ?int $telegramUpdateId = null, string $stage = 'product_research', ?int $timeout = null): array
    {
        $key = $this->settings->geminiApiKeyInUse();
        if ($key === null) {
            return array_map(fn (): GoogleSearchUnavailable => new GoogleSearchUnavailable('ключ Gemini не задан'), $queries);
        }
        $timeout = max(10, min($timeout ?? PHP_INT_MAX, (int) config('services.google_search.timeout', 45)));
        $started = microtime(true);
        $found = $this->round($key, $queries, $telegramUpdateId, $stage, $timeout, false);
        $again = array_filter($found, fn (mixed $outcome): bool => $outcome instanceof GoogleSearchUnanswered && ! $outcome->searched);
        $left = $timeout - (int) ceil(microtime(true) - $started);

        return $again === [] || $left < self::SECOND_ASK_SECONDS ? $found
            : array_replace($found, $this->round($key, array_intersect_key($queries, $again), $telegramUpdateId, $stage, $left, true));
    }

    /**
     * One ask of every query.
     *
     * @param  array<int, string>  $queries
     * @param  bool  $again  whether the same queries were answered without a search a moment ago
     * @return array<int, array<string, mixed>|GoogleSearchUnavailable>
     */
    private function round(string $key, array $queries, ?int $telegramUpdateId, string $stage, int $timeout, bool $again): array
    {
        $model = $this->settings->googleSearchModel();
        $runs = array_map(fn (string $query): AiRun => AiRun::query()->create([
            'telegram_update_id' => $telegramUpdateId, 'provider' => 'gemini', 'model' => $model, 'status' => 'running',
            'prompt' => $query, 'activity' => ['stage' => 'google_search', 'for_stage' => $stage, ...(count($queries) > 1 ? ['together' => count($queries)] : [])],
            'started_at' => now(),
        ]), $queries);
        $answers = $this->ask($key, $model, $queries, $timeout, $again);
        $chunks = array_map(self::chunks(...), $answers);
        $links = [];
        foreach ($chunks as $index => $pages) {
            foreach ($pages as $chunk => $page) {
                $links[$index.':'.$chunk] = $page['web']['uri'];
            }
        }
        $links = $links === [] ? [] : $this->links->resolve($links);

        // A service that answered another query now, or this one a moment ago, is there: a lost call is that query's failure alone.
        $answering = $again || array_filter($answers, is_array(...)) !== [];

        $found = [];
        foreach ($queries as $index => $query) {
            $opened = array_map(fn (int $chunk): ?array => $links[$index.':'.$chunk] ?? null, array_combine(array_keys($chunks[$index]), array_keys($chunks[$index])));
            try {
                $found[$index] = $this->read($runs[$index], $query, $answers[$index], $chunks[$index], $opened, $answering);
            } catch (GoogleSearchUnavailable $unavailable) {
                $found[$index] = $unavailable;
            }
        }

        return $found;
    }

    /**
     * The pages an answer names. The keys stay the chunk indices: groundingSupports point at chunks by index.
     *
     * @param  array<string, mixed>|Throwable  $answer
     * @return array<int, array<string, mixed>>
     */
    private static function chunks(array|Throwable $answer): array
    {
        return $answer instanceof Throwable ? [] : array_slice(array_filter((array) data_get($answer, 'candidates.0.groundingMetadata.groundingChunks', []),
            fn (mixed $chunk): bool => is_string($chunk['web']['uri'] ?? null) && $chunk['web']['uri'] !== ''), 0, max(1, (int) config('services.google_search.max_results', 10)), true);
    }

    /**
     * What one answer is worth: its pages, or the cause of its failure. Either way the run says it.
     *
     * @param  array<string, mixed>|Throwable  $answer
     * @param  array<int, array<string, mixed>>  $chunks
     * @param  array<int, array<string, mixed>|null>  $links  where the pages of the chunks are
     * @param  bool  $answering  whether the service answers, only not this ask
     * @return array<string, mixed> as `search()` returns it
     */
    private function read(AiRun $run, string $query, array|Throwable $answer, array $chunks, array $links, bool $answering): array
    {
        if ($answer instanceof Throwable) {
            $cause = self::causeOf($answer);
            if ($answering && ($answer instanceof ConnectionException || $answer instanceof ProviderOverloadedException)) {
                $this->unanswered($run, $cause);
            }
            $run->update(['status' => 'failed', 'error' => $cause, 'completed_at' => now()]);

            throw new GoogleSearchUnavailable($cause, $answer);
        }

        $candidate = is_array($answer['candidates'][0] ?? null) ? $answer['candidates'][0] : [];
        $metadata = is_array($candidate['groundingMetadata'] ?? null) ? $candidate['groundingMetadata'] : [];
        $googleQueries = array_values(array_filter((array) ($metadata['webSearchQueries'] ?? []), fn (mixed $item): bool => is_string($item) && $item !== ''));
        $run->update(['usage' => $this->usage($answer, $run->model, $googleQueries, $chunks !== [])]);

        if ($candidate === [] || ($chunks === [] && $googleQueries === [])) {
            $reason = (string) ($candidate['finishReason'] ?? $answer['promptFeedback']['blockReason'] ?? '');
            $cause = $candidate === []
                ? 'Gemini вернул пустой ответ'.($reason !== '' ? ' ('.$reason.')' : '')
                : 'Gemini ответил, не выполнив поиск в Google'.($reason !== '' && $reason !== 'STOP' ? ' ('.$reason.')' : '');
            $this->unanswered($run, $cause);
        }

        $found = $this->results($chunks, (array) ($metadata['groundingSupports'] ?? []), $links);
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

    /**
     * @param  array<int, string>  $queries
     * @return array<int, array<string, mixed>|Throwable>
     */
    private function ask(string $key, string $model, array $queries, int $timeout, bool $again): array
    {
        $gateway = new GroundedGeminiGateway(app(Dispatcher::class));
        $provider = new GeminiProvider($gateway, [...(array) config('ai.providers.gemini', []), 'driver' => 'gemini', 'name' => 'gemini', 'key' => $key], app(Dispatcher::class));
        $country = $this->settings->productSearchCountry();
        $prompts = array_map(fn (string $query): string => 'Query: '.$query
            .($country === null ? '' : "\nThe searcher is in country {$country}: a hint for local results, not a filter.")
            .($again ? "\nThe last answer to this query came without a search. Run the Google search first, then write; an answer from memory is of no use." : ''), $queries);
        $send = fn (array $prompts): array => $gateway->answers($provider, $model, self::INSTRUCTIONS, $prompts, [new WebSearch],
            new TextGenerationOptions(maxTokens: self::MOST_TOKENS), $timeout);

        $answers = $send($prompts);
        // One more try for a busy service or a dropped connection; a refusal (key,
        // quota, model) is the same on the second try and is not repeated.
        $dropped = array_filter($answers, fn (mixed $answer): bool => $answer instanceof ProviderOverloadedException || $answer instanceof ConnectionException);
        if ($dropped !== []) {
            usleep(500_000);
            $answers = array_replace($answers, $send(array_intersect_key($prompts, $dropped)));
        }

        return $answers;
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
     * @param  array<int, array<string, mixed>|null>  $links
     * @return array{results: list<array{url: string, title: string, snippet: string, reachable: bool, status: ?int}>, dropped: list<array{link: string, reason: string}>, unopened: int}
     */
    private function results(array $chunks, array $supports, array $links): array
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
        $priority = app(ProductSourcePriority::class);
        $personOnly = app(ReferenceSites::class);
        $results = [];
        $dropped = [];
        $unopened = 0;
        foreach ($chunks as $index => $chunk) {
            $link = $links[$index] ?? ['url' => null, 'reachable' => false, 'status' => null, 'reason' => 'not resolved'];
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
