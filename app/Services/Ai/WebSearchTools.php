<?php

namespace App\Services\Ai;

use App\Ai\Tools\ReadWebPage;
use App\Ai\Tools\SearchGoogle;
use App\Models\ProductSourceAttempt;
use App\Services\Products\ProductSourceAttemptRecorder;
use Laravel\Ai\Providers\Tools\WebSearch;
use Throwable;

/**
 * The web search an agent of the product pipeline gets. While
 * AiSettings::providerFor('google_search') says Gemini, the agent searches
 * Google through SearchGoogle and reads pages through ReadWebPage; otherwise
 * it keeps OpenAI's own web search, exactly as before the switch.
 *
 * A request whose Google search failed once stays on OpenAI's own search to
 * its end: the failure is written to its search journal with the cause (one
 * line per request), and every later agent of that request builds its tools
 * from that line. Bound as scoped, so a request without a Telegram update
 * keeps the same answer for the rest of its job.
 */
class WebSearchTools
{
    public const string ACTOR = 'google_search';

    public const string FALLBACK = 'fallback_openai_search';

    /** @var array<string, true> */
    private array $fellBack = [];

    public function __construct(private readonly AiSettings $settings) {}

    public function delegated(?int $telegramUpdateId): bool
    {
        try {
            return $this->settings->providerFor('google_search') === 'gemini' && ! $this->fellBack($telegramUpdateId);
        } catch (Throwable) {
            // Building an agent must not depend on the settings table being reachable.
            return false;
        }
    }

    /** @return list<object> */
    public function tools(string $stage, ?int $telegramUpdateId, int $maxSearches, int $maxReads): array
    {
        if ($this->delegated($telegramUpdateId)) {
            // Card assembly's text search reads in the assembly's time window, the search in its own.
            $assemblyWindow = $stage === 'text_evidence';

            return [
                new SearchGoogle($telegramUpdateId, $stage, $maxSearches, $assemblyWindow),
                new ReadWebPage($telegramUpdateId, $maxReads, $assemblyWindow),
            ];
        }
        $country = $this->settings->productSearchCountry();

        return [$country === null ? new WebSearch : (new WebSearch)->location(country: $country)];
    }

    /**
     * The lines that tell an agent how it searches when Gemini does the searching.
     * Its other instructions keep saying "web search"; this says what that is now.
     */
    public function instructions(?int $telegramUpdateId, int $maxSearches, int $maxReads, bool $forPhotos = false): string
    {
        if (! $this->delegated($telegramUpdateId)) {
            return '';
        }
        $common = "How web search works in this answer: there is no built-in web search tool. SearchGoogle runs one Google\n"
            ."query and returns the pages Google found - each with its real address, title and the sentence that ties it\n"
            ."to the query; ReadWebPage reads one page's text on the server. Wherever these instructions say web search or\n"
            ."Web Search, they mean these two tools. You choose the queries: one query per SearchGoogle call, up to\n"
            ."{$maxSearches} searches and {$maxReads} page reads in this answer; search again with another query when the\n"
            ."results do not show the exact product.\n";

        return $common.($forPhotos
            ? "There are no image search results: return product pages in page_urls and sources, with empty image_urls\n"
                .'unless you saw an image address in a page\'s text; the server reads the galleries itself.'
            : "Read a page before you rely on it: copy every source_excerpt from text ReadWebPage returned, never from a\n"
                ."search result's sentence, which is Google's summary and not the page's words. There are no image search\n"
                ."results here: image_urls are only addresses you saw in a page's text, otherwise empty. A page ReadWebPage\n"
                .'could not read may still be a source when its search result shows the exact product; say so in applicability_reason.');
    }

    public function fellBack(?int $telegramUpdateId): bool
    {
        if (isset($this->fellBack[(string) $telegramUpdateId])) {
            return true;
        }

        return $telegramUpdateId !== null && ProductSourceAttempt::query()
            ->where('telegram_update_id', $telegramUpdateId)
            ->where('actor', self::ACTOR)
            ->where('decision', self::FALLBACK)
            ->exists();
    }

    /** The request continues with OpenAI's own search; its journal says why, once. */
    public function fallBack(?int $telegramUpdateId, string $stage, string $query, string $cause): void
    {
        $already = $this->fellBack($telegramUpdateId);
        $this->fellBack[(string) $telegramUpdateId] = true;
        if ($already) {
            return;
        }
        app(ProductSourceAttemptRecorder::class)->record([
            'telegram_update_id' => $telegramUpdateId, 'actor' => self::ACTOR, 'phase' => $stage,
            'action' => 'google_search', 'status' => 'failed', 'decision' => self::FALLBACK,
            'message' => 'Поиск в Google через Gemini не удался: '.$cause.'. Этот запрос продолжает встроенный поиск OpenAI.',
            'input' => ['query' => $query],
            'output' => ['reason' => $cause, 'query' => $query],
        ]);
    }
}
