<?php

namespace App\Ai\Tools;

use App\Services\Ai\ProductSearchCancellation;
use App\Services\Ai\ProductSearchTimeBudget;
use App\Services\Products\ProductImageResolver;
use App\Services\Products\ProductSourcePriority;
use App\Services\ProductSearch\Catalogs\ReferenceSites;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * A research agent's page reader while Gemini does the searching: Gemini
 * only finds pages, the server reads them. It is the reader card assembly
 * already uses (ProductImageResolver::fetchAdditionalPageText: the safe HTTP
 * client, a real browser when a plain read finds nothing), confined to the
 * requested host; blocked sites and sites only a person opens are refused.
 */
class ReadWebPage implements Tool
{
    private int $calls = 0;

    public function __construct(
        private readonly ?int $telegramUpdateId,
        private readonly int $maxCalls,
        private readonly bool $assemblyWindow = false,
    ) {}

    public function description(): Stringable|string
    {
        return 'Read the text of one public web page on the server: its specification text and identity_evidence (what the page says it is - title, '
            .'codes, structured product data). Use it to check a page SearchGoogle found and to quote it: copy source_excerpt from this text. '
            .'force_browser opens the page in a real browser when a plain read returned too little (slower). fetched=false gives the reason; '
            .'a page that cannot be read is no evidence about the product. A redirect to another site is reported in final_url: read that address if you need it.';
    }

    public function handle(Request $request): Stringable|string
    {
        $url = trim((string) $request->string('url'));
        if (! in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true) || (string) parse_url($url, PHP_URL_HOST) === '') {
            return $this->json(['fetched' => false, 'url' => $url, 'reason' => 'not a public http(s) address']);
        }
        if (app(ProductSourcePriority::class)->isBlockedUrl($url)) {
            return $this->json(['fetched' => false, 'url' => $url, 'reason' => 'the operator blocked this site']);
        }
        if (app(ReferenceSites::class)->personOnlyHosts([['url' => $url]]) !== []) {
            return $this->json(['fetched' => false, 'url' => $url, 'reason' => 'only a person opens this site; do not use its pages']);
        }
        if (app(ProductSearchCancellation::class)->isCancelled($this->telegramUpdateId)) {
            return $this->json(['fetched' => false, 'url' => $url, 'reason' => 'the search was cancelled']);
        }
        if (++$this->calls > $this->maxCalls) {
            return $this->json(['fetched' => false, 'url' => $url,
                'reason' => "the limit of {$this->maxCalls} page reads for this answer is reached; return the result with what you read"]);
        }
        $time = app(ProductSearchTimeBudget::class);
        if ($this->telegramUpdateId !== null && ! ($this->assemblyWindow
            ? $time->assemblyCanStart($this->telegramUpdateId, 20) : $time->canStart($this->telegramUpdateId, 20))) {
            return $this->json(['fetched' => false, 'url' => $url, 'reason' => 'the search time is used up']);
        }

        $page = app(ProductImageResolver::class)->fetchAdditionalPageText($url, $this->telegramUpdateId, null,
            $request->boolean('force_browser'), $this->assemblyWindow);

        if ($page['blocked_reason'] !== null) {
            return $this->json(['fetched' => false, 'url' => $url, 'final_url' => $page['final_url'],
                'reason' => 'the page redirected to another site ('.$page['final_url'].')']);
        }

        return $this->json([
            'fetched' => $page['text'] !== '',
            'url' => $url,
            'final_url' => $page['final_url'],
            'read_by' => $page['via'],
            'specification_text' => mb_substr($page['text'], 0, 8_000),
            'identity_evidence' => mb_substr($page['identity_evidence'], 0, 2_000),
            ...($page['text'] === '' ? ['reason' => 'the page gave no readable text to the server or its browser'] : []),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'url' => $schema->string()->max(2048)->required()->description('The page address, as SearchGoogle returned it or as a page linked it.'),
            'force_browser' => $schema->boolean()->description('True to read with a real browser even when a plain read returns some text.'),
        ];
    }

    /** @param array<string, mixed> $data */
    private function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
