<?php

namespace App\Ai\Tools;

use App\Services\Ai\GoogleSearchByGemini;
use App\Services\Ai\GoogleSearchUnanswered;
use App\Services\Ai\GoogleSearchUnavailable;
use App\Services\Ai\ProductSearchCancellation;
use App\Services\Ai\ProductSearchTimeBudget;
use App\Services\Ai\WebSearchTools;
use App\Services\Products\ProductSourceAttemptRecorder;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * The research agents' Google search while Gemini does the searching: the
 * agent writes each query, Gemini runs it, the pages come back. The calls of
 * one answer are capped like OpenAI's own search was (max_tool_calls counts
 * only built-in tools, so the cap lives here). A failure of Gemini is not
 * answered here: it is written to the journal and thrown, and the transport
 * asks the same question again with OpenAI's own search. One query without an
 * answer is no such failure (decision of 2026-12-22): asking everything again
 * pays for the whole answer twice and loses Google for the rest of the request,
 * so the agent is told and asks differently.
 *
 * The queries of one step run at once (decision of 2026-12-22): the research asks for up to eleven, and one after another
 * they took a minute of every search. The cap, the journal and the price are the same.
 */
class SearchGoogle implements AnswersTogether
{
    /** So many queries go out at the same time: nearly all of what is gained, and the connection keeps room for the rest of a search. */
    private const int AT_ONCE = 6;

    /** So many queries of one answer brought nothing: there is no search to be had. */
    private const int UNANSWERED = 3;

    private int $calls = 0;

    private int $unanswered = 0;

    /** @var array<array-key, array<string, mixed>|GoogleSearchUnavailable> what the queries of this step brought, by query */
    private array $found = [];

    public function __construct(
        private readonly ?int $telegramUpdateId,
        private readonly string $stage,
        private readonly int $maxCalls,
        private readonly bool $assemblyWindow = false,
    ) {}

    public function description(): Stringable|string
    {
        return 'Search Google for one query and get the pages it found: each with its real address, title and the sentence that ties it to the query. '
            .'You write the query (a model, part number, EAN/UPC, words in any language); call again with another query to search differently. '
            .'It only searches: read a page with ReadWebPage. reachable=false means the site refused a plain request from the server, not that the page is wrong.';
    }

    public function prepare(array $requests): void
    {
        $this->found = [];
        $queries = array_unique(array_filter(array_slice(array_map(self::query(...), $requests), 0, max(0, $this->maxCalls - $this->calls)), filled(...)));
        foreach (count($queries) < 2 ? [] : array_chunk($queries, self::AT_ONCE) as $together) {
            if (app(ProductSearchCancellation::class)->isCancelled($this->telegramUpdateId) || ! $this->hasTime()) {
                return;
            }
            $broken = false;
            foreach (app(GoogleSearchByGemini::class)->searchTogether($together, $this->telegramUpdateId, $this->stage, $this->timeout()) as $index => $found) {
                if ($found instanceof GoogleSearchUnavailable && $found->getPrevious() instanceof RateLimitedException) {
                    // Too many at a time is no exhausted quota: handle() asks this query alone, as it always did.
                    continue;
                }
                $this->found[$together[$index]] = $found;
                $broken = $broken || ($found instanceof GoogleSearchUnavailable && ! $found instanceof GoogleSearchUnanswered);
            }
            if ($broken) {
                // The key or the service itself: the queries still waiting would hear the same.
                return;
            }
        }
    }

    public function handle(Request $request): Stringable|string
    {
        $query = self::query($request);
        if ($query === '') {
            return $this->json(['ok' => false, 'error' => 'The query is empty.']);
        }
        if (app(ProductSearchCancellation::class)->isCancelled($this->telegramUpdateId)) {
            return $this->json(['ok' => false, 'error' => 'The search was cancelled.']);
        }
        if (++$this->calls > $this->maxCalls) {
            return $this->json(['ok' => false, 'error' => "The limit of {$this->maxCalls} Google searches for this answer is reached. Use what you found and return the result."]);
        }
        $found = $this->found[$query] ?? null;
        if ($found === null && ! $this->hasTime()) {
            return $this->json(['ok' => false, 'error' => 'The search time is used up. Return the result with what you found.']);
        }

        try {
            $found ??= app(GoogleSearchByGemini::class)->search($query, $this->telegramUpdateId, $this->stage, $this->timeout());
            throw_if($found instanceof GoogleSearchUnavailable, $found);
        } catch (GoogleSearchUnavailable $unavailable) {
            if ($unavailable instanceof GoogleSearchUnanswered && ++$this->unanswered < self::UNANSWERED) {
                return $this->unanswered($query, $unavailable->getMessage());
            }
            app(WebSearchTools::class)->fallBack($this->telegramUpdateId, $this->stage, $query, $unavailable->getMessage());

            throw $unavailable;
        }

        app(ProductSourceAttemptRecorder::class)->record([
            'telegram_update_id' => $this->telegramUpdateId, 'actor' => WebSearchTools::ACTOR, 'phase' => $this->stage,
            'action' => 'google_search', 'status' => 'completed', 'decision' => $found['results'] === [] ? 'no_results' : 'results',
            'message' => 'Google (Gemini): «'.$query.'» — страниц: '.count($found['results']).($found['dropped'] === [] ? '' : ', не открылись или исключены: '.count($found['dropped'])),
            'input' => ['query' => $query],
            'output' => ['google_queries' => $found['google_queries'], 'ai_run_id' => $found['ai_run_id'],
                'results' => array_map(fn (array $result): array => ['url' => $result['url'], 'title' => $result['title']], $found['results']),
                'dropped' => $found['dropped']],
        ]);

        return $this->json([
            'ok' => true,
            'query' => $query,
            'google_queries' => $found['google_queries'],
            'results' => $found['results'],
            'left_out' => array_map(fn (array $item): string => $item['reason'], $found['dropped']),
            'searches_left' => max(0, $this->maxCalls - $this->calls),
            ...($found['results'] === [] ? ['note' => 'Google found no page for this query. Try another query: the full model, the part number or the EAN alone.'] : []),
        ]);
    }

    private static function query(Request $request): string
    {
        return mb_substr(trim((string) $request->string('query')), 0, 500);
    }

    private function hasTime(): bool
    {
        $time = app(ProductSearchTimeBudget::class);

        return $this->telegramUpdateId === null || ($this->assemblyWindow
            ? $time->assemblyCanStart($this->telegramUpdateId, 15) : $time->canStart($this->telegramUpdateId, 15));
    }

    private function timeout(): ?int
    {
        $time = app(ProductSearchTimeBudget::class);

        return $this->telegramUpdateId === null ? null : ($this->assemblyWindow
            ? $time->assemblyTimeoutFor($this->telegramUpdateId, 45) : $time->timeoutFor($this->telegramUpdateId, 45));
    }

    /** The query is in the journal with its cause; the agent goes on with another one. */
    private function unanswered(string $query, string $cause): string
    {
        app(ProductSourceAttemptRecorder::class)->record([
            'telegram_update_id' => $this->telegramUpdateId, 'actor' => WebSearchTools::ACTOR, 'phase' => $this->stage,
            'action' => 'google_search', 'status' => 'failed', 'decision' => 'unanswered',
            'message' => 'Google (Gemini): «'.$query.'» — без результата: '.$cause.'. Поиск товара остаётся на Google.',
            'input' => ['query' => $query], 'output' => ['reason' => $cause],
        ]);

        return $this->json(['ok' => false, 'query' => $query, 'searches_left' => max(0, $this->maxCalls - $this->calls),
            'error' => 'This query brought no pages, and that says nothing about the product: search again with other words, the full model, the part number or the EAN alone.']);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->max(500)->required()->description('One Google query, as you would type it.'),
        ];
    }

    /** @param array<string, mixed> $data */
    private function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
