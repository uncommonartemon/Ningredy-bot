<?php

namespace App\Ai\Tools;

use App\Ai\Agents\ProductResearchAgent;
use App\Ai\Tools\Concerns\RecordsOperations;
use App\Jobs\ContinueDraftGallerySearch;
use App\Models\AiRun;
use App\Models\AttributeValue;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\ProductSourceAttempt;
use App\Models\ProductSourcePageEvidence;
use App\Models\TelegramUpdate;
use App\Services\Ai\AiErrorPresenter;
use App\Services\Ai\AiSettings;
use App\Services\Ai\ProductSearchCancellation;
use App\Services\Ai\ProductSearchCostBudget;
use App\Services\Ai\ProductSearchTimeBudget;
use App\Services\Ai\StreamingProductResearch;
use App\Services\Catalog\AttributeDictionary;
use App\Services\Catalog\CatalogMap;
use App\Services\Catalog\CatalogPlacement;
use App\Services\Products\ProductCatalogIdentity;
use App\Services\Products\ProductCondition;
use App\Services\Products\ProductImageCandidateDiscovery;
use App\Services\Products\ProductImageResolver;
use App\Services\Products\ProductImageStorage;
use App\Services\Products\ProductInputContext;
use App\Services\Products\ProductPublicDescription;
use App\Services\Products\ProductRequestContext;
use App\Services\Products\ProductResearchConfigurationGuard;
use App\Services\Products\ProductResearchResponseNormalizer;
use App\Services\Products\ProductSourceAttemptRecorder;
use App\Services\Products\ProductSourcePriority;
use App\Services\Products\ProductTextEvidenceContract;
use App\Services\Products\RequiredSpecifications;
use App\Services\Products\SourceIdentityProvenance;
use App\Services\ProductSearch\Catalogs\BrandCatalogs;
use App\Services\ProductSearch\Catalogs\ReferenceSites;
use App\Services\ProductSearch\Codes\ProductCodeLookup;
use App\Services\ProductSearch\Research\InvalidResearchResponse;
use App\Services\ProductSearch\Research\RecoverableProductResearch;
use App\Services\ProductSearch\Research\ResearchSourceRoles;
use App\Services\ProductSearch\Research\ResearchWebSearchTrace;
use App\Services\ProductSearch\Supervision\SearchProgressSupervisor;
use App\Services\Telegram\CatalogTelegramNavigation;
use App\Services\Telegram\PhotoReadingCheck;
use App\Services\Telegram\ProductCardPresenter;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramProgressReporter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Streaming\Events\ProviderToolEvent;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\StreamEvent;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextStart;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

class ResearchProduct implements Tool
{
    use RecordsOperations;

    public function __construct(
        private readonly TelegramUpdate $update,
        private readonly ProductImageResolver $imageResolver,
        private readonly ?ProductSourcePriority $sourcePriority = null,
        private readonly ?ProductPublicDescription $publicDescription = null,
        private readonly ?ProductImageStorage $imageStorage = null,
        private readonly ?ProductResearchResponseNormalizer $responseNormalizer = null,
        private readonly ?ProductCardPresenter $productCards = null,
        private readonly ?StreamingProductResearch $streamingResearch = null,
    ) {}

    /** The query of the current call, so validation can tell the operator's codes from a page's. */
    private string $query = '';

    /** The condition the operator named for the item (used, refurbished, open box), if any. */
    private ?string $statedCondition = null;

    /** @var array{text: string, message_ids: list<int>, follow_up: ?string, unmatched: list<string>}|null */
    private ?array $searchRequest = null;

    /** @var list<array<string, mixed>> what the code databases answered for the barcodes of the request */
    private array $codeEntries = [];

    /** The agent was asked about the product of a typed barcode once in this search. */
    private bool $barcodeAsked = false;

    public function description(): Stringable|string
    {
        return 'Search the internet for a real product, verify its data and create a pending catalog draft. Use for explicit web searches or after local catalog search returns no suitable match.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($this->isCancelled()) {
            return $this->cancelledResult();
        }
        // The condition of the operator's item is written on the card when it is saved; the
        // search looks for the model as for a new one (decision of 2026-11-27, live #705: the
        // query ended in "used", the pages sold the module new, and the card was refused).
        [$query, $this->statedCondition] = ProductCondition::fromSearchQuery(
            trim((string) $request->string('query')),
            in_array($request['condition'] ?? null, ProductCondition::VALUES, true) ? (string) $request['condition'] : null,
        );
        $this->query = $query;
        // The product request may be in earlier messages, the current one only an instruction
        // about the search (live #635, #706); the assistant names them, the server finds them.
        $this->searchRequest = ProductInputContext::rememberSearchRequest($this->update, array_values(array_filter(
            (array) ($request['request_messages'] ?? []), 'is_string')));
        // Live #247: the assistant called this tool twice with the same query in
        // one turn; the second call bought the research again and only then met
        // the draft the first one had made. The same request asking the same
        // question gets the same answer, free.
        $previousDraft = ProductDraft::query()->where('telegram_update_id', $this->update->id)->latest('id')->first();
        if ($previousDraft !== null && ProductSourceAttempt::query()->where('telegram_update_id', $this->update->id)
            ->where('action', 'research_summary')->where('decision', 'found')->where('output->query', $query)->exists()) {
            return $this->json([
                'ok' => true, 'status' => 'already_researched', 'draft_id' => $previousDraft->id,
                'image_count' => $previousDraft->media()->count(),
                'message' => "Этот запрос уже исследован в этом же ходе: черновик #{$previousDraft->id}. Используй этот draft_id; повторно ResearchProduct с тем же запросом не вызывай.",
            ]);
        }
        $payload = is_array($this->update->payload) ? $this->update->payload : [];
        $existingProgressMessageId = (int) ($payload['_progress_message_id'] ?? 0);
        $progress = new TelegramProgressReporter(
            app(TelegramClient::class),
            (string) $this->update->chat_id,
            existingMessageId: $existingProgressMessageId > 0 ? $existingProgressMessageId : null,
            onMessageCreated: function (int $messageId): void {
                $update = $this->update->fresh();

                if (! $update) {
                    return;
                }

                $payload = is_array($update->payload) ? $update->payload : [];
                $payload['_progress_message_id'] = $messageId;
                $update->update(['payload' => $payload]);
                $this->update->setAttribute('payload', $payload);
            },
        );
        $settings = app(AiSettings::class);
        $timeBudget = app(ProductSearchTimeBudget::class);

        // Never buy web research and a gallery when the mandatory final
        // assembly is administratively paused. Catalog reads remain available.
        if (! $settings->specificationReconciliationEnabled()) {
            $message = 'Поиск товара не запущен: сборка готовой карточки выключена в настройках AI. '
                .'Включите «Сборка карточки перед подтверждением». Интернет-поиск и обучение не запускались.';
            app(ProductSourceAttemptRecorder::class)->record([
                'telegram_update_id' => $this->update->id,
                'actor' => 'server', 'phase' => 'search_preflight', 'action' => 'check_card_assembly',
                'status' => 'interrupted', 'decision' => 'configuration_disabled', 'message' => $message,
            ]);

            return $this->json([
                'ok' => false, 'status' => 'configuration_blocked', 'retryable' => false,
                'reason' => 'card_assembly_disabled', 'message' => $message,
            ]);
        }

        if (! $timeBudget->canStart($this->update->id, 60)) {
            $progress->warning('Общий лимит поиска исчерпан; новый долгий этап не запускаю, чтобы корректно завершить запрос.');

            return $this->json([
                'ok' => false,
                'status' => 'time_budget_exhausted',
                'message' => 'Поиск достиг общего лимита времени. Запрос завершён без аварийного падения; его можно повторить отдельно.',
            ]);
        }

        $researchTimeout = $timeBudget->timeoutFor(
            $this->update->id,
            $settings->productResearchTimeoutSeconds(),
        );
        $researchIdleTimeout = min($researchTimeout, $settings->productResearchIdleTimeoutSeconds());
        $progress->withCancelButton($this->update->id);
        $progress->step('1/3 · поиск точной карточки и характеристик', $researchTimeout, $query);
        $provider = $settings->providerFor('product_research');
        $model = $settings->modelFor('product_research');
        $sourcePriority = $this->sourcePriority ?? app(ProductSourcePriority::class);
        $blockedDomains = $sourcePriority->blockedDomains();
        // The agent was told what to avoid and nothing about what already
        // works, so every search went shopping somewhere new and paid to learn
        // that shop from scratch: 111 recipes trained across this catalog, and
        // exactly two of them ever used a second time. These are the shops the
        // pipeline can already open. It is a preference, not a restriction -
        // the exact product still outranks a familiar address, and a search
        // that only ever revisited the same shops would never grow the list.
        $provenDomains = $sourcePriority->provenDomains();
        $inputContext = ProductInputContext::forUpdate($this->update);
        // Barcodes in the request are looked up in structured databases first.
        // A hint the agent may use or reject, never a verdict; any failure here
        // only means the ordinary web search runs as it always did.
        $codeLookup = app(ProductCodeLookup::class);
        $queryGtins = ProductCodeLookup::gtins($query);
        $codeHints = collect($queryGtins === [] ? [] : $codeLookup->lookup($queryGtins, null, [], $this->update->id, 'product_research'))
            ->filter(fn (array $result): bool => $result['found'])
            ->map(fn (array $result): array => array_intersect_key($result, array_flip(['source', 'code', 'title', 'brand', 'part_number', 'gtins', 'page_url', 'color'])))
            ->values()->all();
        // Research named one thing under two keys (display_size beside screen_size)
        // because it never saw which keys the catalog already has.
        // The whole dictionary with the other names each key answers to: a shortened list
        // of the most used keys left the rest to be named again (decision of 2026-11-13).
        $vocabulary = app(AttributeDictionary::class)->vocabulary();
        // The brand's own catalog for a brand named in the request: where it is and
        // how a code is found there. Icecat, when it answered, keeps its priority.
        $brandCatalogs = app(BrandCatalogs::class);
        $catalogHints = $brandCatalogs->hints($brandCatalogs->forText($query), BrandCatalogs::codesIn($query));
        $this->codeEntries = $codeHints;
        $this->barcodeAsked = false;
        // The operator's reference sites per kind of product: the agent decides which fit.
        $referenceSites = app(ReferenceSites::class);
        $referenceHints = $referenceSites->hints(BrandCatalogs::codesIn($query));
        $personSites = $referenceSites->personSites();
        $researchPrompt = $query
            .PHP_EOL.'Input provenance and prioritized search alternatives (observations are not additional mandatory requirements): '
            .json_encode($inputContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            .($blockedDomains === [] ? '' : PHP_EOL.'Never search or return these blocked domains: '.implode(', ', $blockedDomains))
            .($provenDomains === [] ? '' : PHP_EOL.'This catalog already knows how to read product pages on these shops: '
                .implode(', ', $provenDomains)
                .'. When one of them genuinely sells the exact requested product, include its product page among the sources.'
                .' Never return a page from them for a different model, and never let this list narrow the search:'
                .' an exact match anywhere else is always worth more than a familiar domain.')
            .($codeHints === [] ? '' : PHP_EOL.'Structured product database results for codes in the request (hints, not verification; '
                .'track record: '.json_encode($codeLookup->trackRecord()).'): '
                .json_encode($codeHints, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                .'. A complete barcode names one product: when the words of the request name another one, the barcode decides and those words go to'
                .' request_differences. Ignore an entry only when pages show its code on a different product; then search as usual.'
                .' Report your decision in code_lookup_verdict.')
            .($catalogHints === [] ? '' : PHP_EOL.'The brand\'s own catalog (the manufacturer\'s reference for codes, specifications and photos): '
                .json_encode($catalogHints, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                .'. Look the exact code up there first, with the search given, and list the page you find among the sources'
                .' as the manufacturer\'s page; structured database results above, when present, still come first.')
            .($referenceHints === [] ? '' : PHP_EOL.'Reference sites the operator keeps for particular kinds of products ("for" says which, "take" what they may supply): '
                .json_encode($referenceHints, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                .'. When the product is of a listed kind, look its exact code or model up on those sites with the search given, and list each page'
                .' you find among the sources with only the roles "take" allows: a facts-only site never supplies photos. A page there must still'
                .' show the selected code or full model like any source. Report every listed site you considered in reference_site_results.')
            .($personSites === [] ? '' : PHP_EOL.'Sites only a person opens (the operator gets their links; the bot never uses their pages as a source'
                .' or a photo page): '.implode(', ', $personSites).'. Do not search them and never return their pages among the sources.')
            .($vocabulary === '' ? '' : PHP_EOL.'Specification keys this catalog already uses: '.$vocabulary
                .'. Give a specification one of these keys when it means the same thing; a new snake_case key only'
                .' for a concept not on the list. Two keys for one thing split the storefront filter in two.');
        $run = AiRun::query()->create([
            'telegram_update_id' => $this->update->id,
            'provider' => $provider,
            'model' => $model,
            'status' => 'running',
            'prompt' => $researchPrompt,
            'activity' => ['stage' => 'research'],
            'started_at' => now(),
        ]);

        try {
            // The stream trace is written over the whole column; keep the stage label in it.
            $activity = ['stage' => 'research'];
            $lastActivityWrite = 0.0;
            $cancelled = false;
            $reportedActivity = [];
            $webSearchItems = [];
            $recordActivity = function (StreamEvent $event) use (
                &$run,
                $progress,
                &$activity,
                &$lastActivityWrite,
                &$cancelled,
                &$reportedActivity,
                &$webSearchItems,
            ): void {
                $now = microtime(true);
                $stage = $event instanceof ProviderToolEvent
                    ? $event->type.'.'.$event->status
                    : $event->type();
                $traceable = $event instanceof StreamStart
                    || $event instanceof ProviderToolEvent
                    || $event instanceof TextStart
                    || $event instanceof StreamEnd;

                if ($event instanceof ProviderToolEvent && $event->type === 'web_search_call') {
                    $activity['provider_web_search_items'] = ResearchWebSearchTrace::record(
                        $activity['provider_web_search_items'] ?? [], $event,
                    );
                }

                if ($traceable && count(array_filter(array_keys($activity), 'is_int')) < 50) {
                    $activity[] = [
                        'at' => now()->toIso8601String(),
                        'stage' => $stage,
                    ];
                }

                if ($traceable || $now - $lastActivityWrite >= 5) {
                    $run->update([
                        'activity' => $activity,
                        'last_activity_at' => now(),
                    ]);
                    $lastActivityWrite = $now;
                    $cancelled = $this->isCancelled();
                }

                if ($event instanceof ProviderToolEvent && $event->type === 'web_search_call' && $event->itemId !== '') {
                    $webSearchItems[$event->itemId] = true;
                }
                if ($cancelled) {
                    return;
                }

                if ($event instanceof StreamStart && ! isset($reportedActivity['connected'])) {
                    $reportedActivity['connected'] = true;
                    $progress->info('OpenAI ответил; поток Web Search подключён.');
                }

                if ($event instanceof ProviderToolEvent && $event->type === 'web_search_call') {
                    if ($event->itemId !== '') {
                        $webSearchItems[$event->itemId] = true;
                    }

                    $key = 'web_search.'.$event->status;

                    if (isset($reportedActivity[$key])) {
                        return;
                    }

                    $reportedActivity[$key] = true;
                    $message = match ($event->status) {
                        'in_progress' => 'Web Search запущен.',
                        'searching' => 'Web Search ищет точные страницы товара.',
                        'completed' => 'Web Search завершён; анализирую результаты.',
                        default => null,
                    };

                    if ($message !== null) {
                        $progress->info($message);
                    }
                }
            };

            try {
                $research = app(RecoverableProductResearch::class)->run(
                    $run,
                    $this->streamingResearch ?? app(StreamingProductResearch::class),
                    $researchPrompt,
                    $provider,
                    $model,
                    $researchTimeout,
                    $researchIdleTimeout,
                    fn (array $data): array => $this->validateCorrectedResearchResponse($data),
                    $recordActivity,
                    fn (int $seconds) => $this->isCancelled() ? null : $progress->info(
                        'Другой тяжёлый AI-этап ещё выполняется; этот поиск продолжится примерно через '.$seconds.' сек.',
                    ),
                    function () use ($progress, &$webSearchItems, &$activity): void {
                        $progress->info('Ответ поиска пришёл неполным или не прошёл проверку; агент восстанавливает его по сохранённым данным.');
                        $webSearchItems = [];
                        $activity = ['stage' => 'research'];
                    },
                );
                $response = $research['response'];
            } finally {
                // /reset already acknowledged cancellation; do not resurrect
                // its obsolete progress message after the provider returns.
                if ($this->update->fresh()?->status !== 'cancelled') {
                    $progress->clearCancelButton();
                }
            }

            // Cancellation is still checked after the provider returns; the
            // streamed transport now limits silent waits, but it cannot
            // interrupt local post-processing already in progress.
            if ($this->isCancelled()) {
                return $this->cancelledResult($run, $response, count($webSearchItems));
            }

            $progress->info('Результат поиска получен; проверяю совпадение и источники.');
            $data = $research['data'];

            if ($this->isCancelled()) {
                return $this->cancelledResult($run, $response, count($webSearchItems));
            }

            $publicDescription = $this->publicDescription ?? app(ProductPublicDescription::class);
            $normalizedDescription = $publicDescription->normalize($data);
            $data['description'] = $normalizedDescription['description'];
            $data['research_notes'] = $normalizedDescription['research_notes'];
            $reportedSources = $data['sources'];
            $data['sources'] = $sourcePriority->sortSources($reportedSources, $data['brand'] ?? null);
            // Text evidence has its own ledger: a PDF or a second observation
            // of the same field must not disappear with gallery dedup/ranking.
            // A page kept only as a compatible photo candidate sells another
            // configuration: its quotations are not facts of the selected one.
            $photoOnly = collect($reportedSources)->reject(fn (array $source): bool => ResearchSourceRoles::maySupplyFacts($source))
                ->map(fn (array $source): string => rtrim((string) $source['url'], '/'))->all();
            $data['specification_evidence'] = array_values(array_filter($data['specification_evidence'] ?? [],
                fn (array $fact): bool => ! $sourcePriority->isBlockedUrl($fact['source_url'])
                    && ! in_array(rtrim((string) $fact['source_url'], '/'), $photoOnly, true)));
            if (is_array($data['code_lookup_verdict'] ?? null)) {
                $codeLookup->recordVerdict($this->update->id, (string) ($data['code_lookup_verdict']['decision'] ?? ''),
                    (string) ($data['code_lookup_verdict']['reason'] ?? ''), 'product_research');
            }
            if ($referenceHints !== []) {
                $referenceSites->record(array_values((array) ($data['reference_site_results'] ?? [])), $this->update->id);
            }
            $officialGallery = $data['status'] === 'found' ? $this->officialGallery($codeLookup, $data, $queryGtins) : null;
            if ($officialGallery !== null) {
                // The agent may list the same datasheet page itself (it saw it in the hint) as a
                // facts-only database entry; that entry must not shadow the gallery (live #439).
                $officialUrl = ProductImageStorage::normalizeCandidateUrl($officialGallery['source']['url']);
                $officialId = (string) ($officialGallery['icecat_id'] ?? '');
                $data['sources'] = [...array_values(array_filter($data['sources'], fn (array $source): bool => ProductImageStorage::normalizeCandidateUrl((string) ($source['url'] ?? '')) !== $officialUrl
                    // The same record under another spelling of its page address: the number in the address says so.
                    && ($officialId === '' || ProductCodeLookup::icecatIdFromUrl((string) ($source['url'] ?? '')) !== $officialId))),
                    $officialGallery['source']];
            }
            // After Icecat: the brand's catalog by the selected product's own codes.
            $catalogSources = $data['status'] === 'found'
                ? $brandCatalogs->sourcesFor($data['brand'] ?? null, $this->selectedCodes($data), $data['model'] ?? null, $this->update->id) : [];
            foreach ($catalogSources as $catalogSource) {
                $catalogUrl = ProductImageStorage::normalizeCandidateUrl($catalogSource['source']['url']);
                $data['sources'] = [...array_values(array_filter($data['sources'], fn (array $source): bool => ProductImageStorage::normalizeCandidateUrl((string) ($source['url'] ?? '')) !== $catalogUrl)),
                    $catalogSource['source']];
            }
            if ($catalogSources !== []) {
                app(ProductSourceAttemptRecorder::class)->record(['telegram_update_id' => $this->update->id, 'actor' => 'server',
                    'product_url' => $catalogSources[0]['source']['url'], 'phase' => 'brand_catalog', 'action' => 'offer_brand_catalog',
                    'status' => 'completed', 'decision' => 'queued_after_icecat', 'output' => ['sources' => count($catalogSources),
                        'brand' => $data['brand'] ?? null, 'images' => collect($catalogSources)->sum(fn (array $item): int => count($item['source']['image_urls']))]]);
            }
            $attemptRecorder = app(ProductSourceAttemptRecorder::class);
            $blockedSourceCount = 0;
            foreach ($reportedSources as $source) {
                $blocked = $sourcePriority->isBlockedUrl((string) $source['url']);
                $blockedSourceCount += (int) $blocked;
                $attemptRecorder->record([
                    'telegram_update_id' => $this->update->id,
                    'product_url' => $source['url'],
                    'actor' => 'web_search',
                    'phase' => 'product_research',
                    'action' => 'candidate_source',
                    'status' => $blocked ? 'blocked' : 'completed',
                    'decision' => $blocked ? 'reject_global_block' : 'accept_candidate',
                    'output' => $source,
                ]);
            }
            $researchSummary = 'Запрос #'.$this->update->id.': исследование — '.$data['status']
                .'; найдено адресов: '.count($reportedSources).', исключено по бану домена: '.$blockedSourceCount
                .', передано дальше: '.count($data['sources']).'. Это кандидаты, ещё не проверенные галереи.';
            $attemptRecorder->record([
                'telegram_update_id' => $this->update->id,
                'product_url' => $data['primary_source_url'] ?? '',
                'actor' => 'server', 'phase' => 'product_research', 'action' => 'research_summary',
                'status' => 'completed', 'decision' => $data['status'], 'message' => $researchSummary,
                'output' => [
                    'reported_count' => count($reportedSources), 'domain_blocked_count' => $blockedSourceCount,
                    'remaining_count' => count($data['sources']),
                    'query' => $query, 'ai_run_id' => $run->id,
                    'web_search_calls' => count($webSearchItems),
                    'usage' => $response->usage->toArray(),
                    'research_notes' => $data['research_notes'] ?? null,
                    'selected_product' => array_intersect_key($data, array_flip(['title', 'brand', 'model', 'color', 'specifications'])),
                    'unconfirmed_operator_codes' => array_values((array) ($data['unconfirmed_operator_codes'] ?? [])),
                    'request_differences' => array_values((array) ($data['request_differences'] ?? [])),
                    'sources' => $data['sources'],
                ],
            ]);
            $progress->info($researchSummary);
            // Warn before photos and assembly are bought, then keep searching
            // for the closest real product instead of stopping (live #429-#431).
            $unconfirmedCodes = array_values(array_filter((array) ($data['unconfirmed_operator_codes'] ?? []),
                fn (mixed $code): bool => is_string($code) && trim($code) !== ''));
            $misread = ProductResearchConfigurationGuard::misreadLabelCode($data, $this->typedByOperator());
            if ($data['status'] === 'found' && $misread !== null) {
                $progress->info($misread[2]
                    ? '⚠️ Код набран как '.$misread[0].' — такого нет ни на одной странице. У товара на страницах — '.$misread[1]
                        .', отличие только в похожих знаках (O и 0, I и 1): ищу по нему. Расхождение покажу у кнопки «Добавить».'
                    : '⚠️ Код с этикетки прочитан как '.$misread[0].' — такого нет ни на одной странице. На страницах этого товара — '
                        .$misread[1].', всё остальное с этикетки совпадает: ищу по нему. Расхождение покажу у кнопки «Добавить».');
                $unconfirmedCodes = array_values(array_filter($unconfirmedCodes, fn (string $code): bool => $code !== $misread[0]));
            }
            if ($data['status'] === 'found' && $unconfirmedCodes !== []) {
                $progress->info('⚠️ Не найдено ни на одной странице: '.implode(', ', $unconfirmedCodes)
                    .'. Продолжаю поиск по ближайшему товару: '.($data['title'] ?? $data['model'] ?? 'без названия')
                    .'. Код оставлю в карточке как указанный тобой.');
            }
            if ($data['status'] === 'found') {
                // Every later agent and the card beside the add button read the
                // differences from the request itself (live #215).
                ProductRequestContext::rememberDifferences($this->update, $data, $misread);
            }

            if ($data['status'] === 'found') {
                // Already checked inside RecoverableProductResearch's callback,
                // so an unusable found response is repaired before reaching here.
                $primarySource = $this->primarySource($data['sources']);
                $data['primary_source_url'] = $primarySource['url'];
                // Direct image URLs are optional seeds. stage() owns the one
                // Playwright pass after the draft is persisted, so research
                // never repeats the browser work or requires gallery URLs.
                $data['image_urls'] = $sourcePriority->sortUrls([
                    ...($primarySource['image_urls'] ?? []),
                    ...($data['image_urls'] ?? []),
                ], $data['brand'] ?? null, [$primarySource]);
            }

            $run->update([
                'invocation_id' => $response->invocationId,
                'status' => 'completed',
                'response' => $data,
                'usage' => [
                    ...$response->usage->toArray(),
                    'web_search_calls' => count($webSearchItems),
                ],
                'completed_at' => now(),
            ]);

            if ($data['status'] !== 'found') {
                $notFound = [
                    'ok' => true,
                    'status' => $data['status'],
                    'web_search_calls' => count($webSearchItems),
                ];
                $reason = trim((string) ($data['research_notes'] ?? ''));

                if ($reason !== '') {
                    $notFound['reason'] = mb_substr($reason, 0, 2000);
                }
                $progress->done('Исследование завершено: подходящий товар не подтверждён. Запрос #'.$this->update->id);

                return $this->json($notFound);
            }

            // The card carries the condition the operator named; an observed offer's other
            // condition stays a request difference. A condition row among the facts is the
            // offer's, not the product's: the card's condition is its own field.
            $data['condition'] = $this->statedCondition ?? $data['condition'] ?? 'new';
            $data['specifications'] = ProductCondition::withoutConditionRows($data['specifications'] ?? []);
            $catalogIdentity = app(ProductCatalogIdentity::class);
            $existingProduct = $catalogIdentity->find($data, $data['condition'] ?? 'new', activeOnly: true);

            if ($this->isCancelled()) {
                return $this->cancelledResult($run, $response, count($webSearchItems));
            }

            if ($existingProduct) {
                // Deterministic, not left to the AI's own wording: the exact
                // same identity match that would otherwise create a new
                // draft instead shows the real published card straight away
                // - a free-text "you already have this" without the photo
                // and current data is a worse answer than the card itself.
                try {
                    ($this->productCards ?? app(ProductCardPresenter::class))->send(
                        app(TelegramClient::class),
                        (string) $this->update->chat_id,
                        $existingProduct,
                        // A repeat of a product that sleeps (operator, 2026-11-11): its card says so
                        // and carries the button that puts it back, instead of a second card.
                        $existingProduct->isOnSale() ? '✅ Такой товар уже есть в каталоге' : '💤 Такой товар уже есть в каталоге: он снят с продажи',
                        $existingProduct->isOnSale() ? null : app(CatalogTelegramNavigation::class)->product($existingProduct),
                        condition: $data['condition'] ?? 'new',
                        variantId: $catalogIdentity->variant($existingProduct, $data['specifications'] ?? [], $data['condition'] ?? 'new', activeOnly: true, model: $data['model'] ?? null)?->id,
                        telegramUserId: $this->update->telegram_user_id,
                    );
                } catch (Throwable $exception) {
                    report($exception);
                }

                // Live 2026-11-02: research found an SSD's speeds, the product already
                // existed, and the found facts were dropped here; the operator who had
                // asked for exactly those speeds was told the page had no numbers.
                $foundSpecifications = $this->specificationsMissingFrom($existingProduct, $data['specifications'] ?? []);

                return $this->json([
                    'ok' => true,
                    'status' => 'already_in_catalog',
                    'product_id' => $existingProduct->id,
                    'title' => $existingProduct->title,
                    'active' => $existingProduct->is_active,
                    ...$existingProduct->siteState(),
                    'found_specifications' => $foundSpecifications,
                    ...($foundSpecifications === [] ? [] : ['message' => 'found_specifications — характеристики со страниц, которых в товаре нет.'
                        .' Если оператор просил их дописать, передай нужные в AddProductSpecifications (facts_json, как есть): повторный поиск не нужен.']),
                ]);
            }

            $result = $this->recordOperation(
                $this->update,
                class_basename(self::class),
                'create_product_draft',
                ['query' => $query],
                function () use ($data, $run, $officialGallery, $catalogSources): array {
                    if ($this->isCancelled()) {
                        return ['ok' => true, 'status' => 'cancelled'];
                    }
                    // The search's own text, cleaned above: the guard may clean it again at approval.
                    $draft = ProductDraft::withSearchText(fn (): ProductDraft => ProductDraft::query()->create([
                        'telegram_update_id' => $this->update->id,
                        'ai_run_id' => $run->id,
                        'requested_by_telegram_user_id' => $this->update->telegram_user_id,
                        'title' => $data['title'],
                        'brand' => $data['brand'],
                        'model' => $data['model'],
                        'product_type' => $data['product_type'] ?? null,
                        'category' => $data['category'] ?? null,
                        'category_placement' => $data['category_placement'] ?? null,
                        'color' => $data['color'],
                        'condition' => $data['condition'] ?? 'new',
                        'description' => $data['description'],
                        'research_notes' => $data['research_notes'],
                        'specifications' => $data['specifications'],
                        'specification_evidence' => $data['specification_evidence'],
                        'sources' => $data['sources'],
                        'primary_source_url' => $data['primary_source_url'],
                        'official_source_url' => $data['official_source_url'],
                        'image_urls' => $data['image_urls'],
                        'confidence' => $data['confidence'],
                    ]));
                    foreach ($catalogSources as $catalogSource) {
                        if ($catalogSource['specification_text'] !== '') {
                            ProductSourcePageEvidence::query()->updateOrCreate(
                                ['product_draft_id' => $draft->id, 'url_hash' => hash('sha256', ProductImageStorage::normalizeCandidateUrl($catalogSource['source']['url']))],
                                ['url' => $catalogSource['source']['url'], 'specification_text' => $catalogSource['specification_text'], 'captured_via' => 'brand_catalog'],
                            );
                        }
                    }
                    if ($officialGallery !== null && $officialGallery['specification_text'] !== '') {
                        // The database datasheet becomes an observed page the
                        // assembly agent may cite or ignore like any other.
                        ProductSourcePageEvidence::query()->updateOrCreate(
                            ['product_draft_id' => $draft->id, 'url_hash' => hash('sha256', ProductImageStorage::normalizeCandidateUrl($officialGallery['source']['url']))],
                            ['url' => $officialGallery['source']['url'], 'specification_text' => $officialGallery['specification_text'], 'captured_via' => 'icecat'],
                        );
                    }

                    return [
                        'status' => 'found',
                        'draft_id' => $draft->id,
                        'title' => $draft->title,
                        'brand' => $draft->brand,
                        'model' => $draft->model,
                        'category' => $draft->category,
                        'color' => $draft->color,
                        'description' => $draft->description,
                        'research_notes' => $draft->research_notes,
                        'specifications' => $draft->specifications,
                        // The category's required characteristics research did not find: the card
                        // names them; the assistant may say so too, but never asks mid-search.
                        'missing_required_specifications' => RequiredSpecifications::forDraft($draft),
                        'sources' => $draft->sources,
                        'primary_source_url' => $draft->primary_source_url,
                        'official_source_url' => $draft->official_source_url,
                        'image_urls' => $draft->image_urls,
                        'confidence' => (float) $draft->confidence,
                    ];
                },
                ProductDraft::class,
            );

            $draft = ProductDraft::query()->find($result['draft_id'] ?? null);

            if ($this->isCancelled()) {
                return $this->cancelledResult($run);
            }

            if ($draft && $draft->status === 'pending_review' && ! $draft->images_staged_at) {
                $imageStageTimeout = $timeBudget->timeoutFor(
                    $this->update->id,
                    $settings->browserScoutTimeoutSeconds()
                        + ($settings->galleryRecipeTimeoutSeconds() * (1 + $settings->galleryTrainingMaxRounds()))
                        + ($settings->browserTimeoutSeconds() * $settings->galleryTrainingMaxRounds())
                        + $settings->imageDiscoveryTimeoutSeconds()
                        + (2 * $settings->imageVisionTimeoutSeconds()),
                );
                $progress->step(
                    '2/3 · Playwright-галерея, загрузка и резервный поиск',
                    $imageStageTimeout,
                    $draft->primary_source_url ?: null,
                );
                $imageCount = ($this->imageStorage ?? app(ProductImageStorage::class))->stage(
                    $draft,
                    fn (string $message) => $this->isCancelled() ? null : $progress->info($message),
                );
            } else {
                $imageCount = $draft?->media()->count() ?? 0;
            }

            if ($this->isCancelled()) {
                return $this->cancelledResult($run);
            }

            $gallerySearchStopReason = $draft?->fresh()->gallery_search_stop_reason;
            $textOnlyResult = $draft?->status === 'pending_review'
                && $imageCount === 0
                && ! $draft->reconciliationPending();
            // A stop is only ever a dead end when the request itself decided
            // there is nothing left worth trying (identity conflict, no
            // candidates at all). Running out of money/time, or trying every
            // known and AI-discovered source without a match, are all
            // resumable - a fresh continuation cycle gets its own budget and
            // explores genuinely new candidates, so none of them should
            // leave the user with a dead draft and no way to keep going.
            $galleryPaused = $draft
                && $imageCount === 0
                && ! $draft->hasReadyVerifiedPartial()
                && in_array($gallerySearchStopReason, ['cost_budget', 'time_budget', 'exhausted'], true);

            if ($galleryPaused) {
                // The photo pass chose its stop reason before final assembly.
                // Assembly may have consumed the last money since that check.
                // Preserve that real limit instead of queueing another cycle.
                if ($gallerySearchStopReason === 'exhausted'
                    && app(ProductSearchCostBudget::class)->exceeded($this->update->id)) {
                    $gallerySearchStopReason = 'cost_budget';
                    $draft->update(['gallery_search_stop_reason' => $gallerySearchStopReason]);
                }
                // The watcher's "end the photo search" stands for the whole request:
                // no automatic cycle after it (live #178 ran four more, each forgetting it).
                $watcherEnded = app(SearchProgressSupervisor::class)->deliverNowReason($this->update->id);
                $automaticallyContinuing = $watcherEnded === null && ($gallerySearchStopReason === 'exhausted'
                    || ($gallerySearchStopReason === 'time_budget'
                        && app(ProductSearchCostBudget::class)->hasRemaining($this->update->id)));
                // 'exhausted' means every source tried so far came up empty,
                // but the request's own time/cost budget (tracked per
                // telegram_update_id) is not actually used up yet - a
                // continuation cycle reusing the same update id still shares
                // that same remaining allowance, so it can be queued right
                // away instead of waiting for the user to press the button.
                // cost_budget/time_budget means the allowance itself is
                // gone, so only an explicit user action (fresh budget) can
                // resume it.
                if ($watcherEnded !== null) {
                    $progress->warning('Наблюдатель закончил поиск фото: '.$watcherEnded.' Автоматическое продолжение не запускается; продолжить можно кнопкой под карточкой.');
                } elseif ($gallerySearchStopReason === 'exhausted') {
                    $progress->warning('Все известные и найденные AI-поиском источники проверены без результата. Автоматически продолжаю поиск новым циклом.');
                    ContinueDraftGallerySearch::dispatch(
                        $draft->id,
                        (string) $this->update->chat_id,
                        $this->update->id,
                        $this->update->id,
                    )->afterCommit();
                } elseif ($gallerySearchStopReason === 'time_budget'
                    && app(ProductSearchCostBudget::class)->hasRemaining($this->update->id)) {
                    $progress->info('Технический запуск завершён; автоматически продолжаю поиск с оставшимся денежным бюджетом.');
                } else {
                    $progress->warning('Лимит текущего запуска достигнут. Черновик сохранён, поиск можно продолжить отдельным бюджетным циклом.');
                }

                // Assembly already produced a verified text card. A photo
                // budget stop must not hide it, but a live continuation still
                // owns delivery until the existing search policy finishes.
                if ($automaticallyContinuing || ! $textOnlyResult) {
                    return $this->json([
                        ...$result,
                        'ok' => true,
                        'status' => $automaticallyContinuing ? 'gallery_search_continuing' : 'gallery_search_paused',
                        'draft_id' => $draft->id,
                        'image_count' => 0,
                        'message' => $automaticallyContinuing
                            ? 'Информация сохранена; поиск фотографий продолжается автоматически с тем же денежным бюджетом.'
                            : 'Информация сохранена; поиск фотографий приостановлен и доступен для продолжения.',
                    ]);
                }
            }

            $result['image_count'] = $imageCount;
            $draft->refresh();
            $sourceUrl = trim((string) $draft->primary_source_url);
            if ($draft->reconciliationPending()) {
                $previewCount = count($draft->verifiedPhotoPaths());
                $partialPhotos = $previewCount > 0;
                if ($partialPhotos) {
                    $progress->warning("Частичный результат: фото — {$previewCount}. Отправляю найденное; характеристики ещё не согласованы.");
                } else {
                    $progress->failed('Сборка карточки не завершена', 'Пригодных фото пока нет. Черновик сохранён для продолжения.');
                }

                return $this->json([
                    'ok' => true, 'status' => $partialPhotos ? 'partial_result' : 'card_assembly_paused',
                    'draft_id' => $draft->id, 'image_count' => $imageCount,
                    'partial_photo_result' => $partialPhotos,
                    'partial_photo_count' => $previewCount,
                    'ready_for_approval' => false,
                    'stop_reason' => $draft->gallery_search_stop_reason,
                    'message' => $partialPhotos
                        ? 'Поиск сохранил фотографии. Сохрани draft_id: приложение отправит найденные фото как частичный результат. Характеристики ещё не согласованы; не объявлять готовый товар, не предлагать публикацию и не запускать поиск заново в этом запросе.'
                        : 'Поиск не завершил сборку согласованной карточки. Не предлагать принятие или отдельную ручную сверку.',
                ]);
            }
            // Assembly may have corrected the initial research values. Return
            // the final card, not the obsolete pre-gallery snapshot.
            $result = [...$result, ...$draft->only([
                'title', 'model', 'color', 'description', 'specifications',
                'sources', 'primary_source_url', 'image_urls',
            ]), 'ready_for_approval' => $imageCount > 0, 'text_only_result' => $textOnlyResult,
                // Live #223: "поиск фото продолжается" was told after the search had
                // stopped at its time limit with no photo; the state is said, not inferred.
                ...($imageCount === 0 ? ['photo_search' => 'stopped', 'photo_search_stop_reason' => $draft->gallery_search_stop_reason,
                    'message' => 'Поиск фото остановлен без пригодных фото. Скажи это прямо; продолжить можно кнопкой под карточкой. Не пиши, что поиск фото продолжается.'] : []),
            ];
            $progress->done(
                '3/3 · черновик #'.$draft->id.' готов, фото: '.$imageCount
                .($sourceUrl !== '' ? "\n🔗 {$sourceUrl}" : ''),
            );

            return $this->json($result);
        } catch (Throwable $exception) {
            if ($this->isCancelled()) {
                $run->update(['error' => mb_substr($exception->getMessage(), 0, 5000)]);

                return $this->cancelledResult($run);
            }
            $errors = app(AiErrorPresenter::class);
            app(ProductSourceAttemptRecorder::class)->record([
                'telegram_update_id' => $this->update->id,
                'actor' => 'server', 'phase' => 'product_pipeline', 'action' => 'pipeline_exception',
                'status' => 'interrupted', 'decision' => 'exception',
                'message' => mb_substr($exception->getMessage(), 0, 5000),
                'output' => ['ai_run_id' => $run->id, 'exception_class' => $exception::class],
            ]);

            if ($errors->present($exception)['retryable']) {
                $retryAfter = $errors->retryAfterSeconds($exception);
                $progress->info($retryAfter !== null
                    ? 'Временная пауза AI; поиск продолжится автоматически примерно через '.$retryAfter.' сек.'
                    : 'Временная пауза AI; поиск продолжится автоматически.');
            } else {
                $progress->failed('Поиск товара', $exception);
            }
            $run->update([
                'status' => 'failed',
                'error' => mb_substr($exception->getMessage(), 0, 5000),
                'completed_at' => now(),
            ]);

            if ($exception instanceof InvalidResearchResponse && $exception->reason === 'provider_unread') {
                return $this->json(['ok' => false, 'status' => 'research_interrupted', 'retryable' => false,
                    'reason' => $exception->reason, 'blocked_by' => [], 'agent_comment' => null,
                    'message' => AiErrorPresenter::PROVIDER_UNREAD.' Передай оператору именно эту причину своими словами, без догадок и без предложения повторить поиск.']);
            }
            if ($exception instanceof InvalidResearchResponse) {
                $notes = $exception->evidence['result']['research_notes'] ?? null;

                return $this->json(['ok' => false, 'status' => 'research_interrupted', 'retryable' => false,
                    'reason' => $exception->reason,
                    'blocked_by' => array_keys((array) ($exception->evidence['validation_errors'] ?? [])),
                    'agent_comment' => is_string($notes) && $notes !== '' ? mb_substr($notes, 0, 800) : null,
                    'message' => 'Не удалось восстановить полный ответ поиска в текущем запуске. Это не означает, что товар не найден. Полученные данные сохранены в журнале. Если blocked_by называет selected_identity, объясни, что модель или комплектация не подтверждена однозначно, и перескажи agent_comment своими словами. Не запускай поиск повторно без запроса пользователя.']);
            }

            throw $exception;
        }
    }

    private function isCancelled(): bool
    {
        return app(ProductSearchCancellation::class)->isCancelled($this->update->id);
    }

    private function cancelledResult(?AiRun $run = null, ?AgentResponse $response = null, int $webSearchCalls = 0): string
    {
        if ($run) {
            $metadata = $response ? [
                'invocation_id' => $response->invocationId,
                'usage' => [...$response->usage->toArray(), 'web_search_calls' => $webSearchCalls],
            ] : [];
            $run->update([
                ...$metadata,
                'status' => 'completed',
                'response' => ['status' => 'cancelled'],
                'completed_at' => now(),
            ]);
        }

        return $this->json(['ok' => true, 'status' => 'cancelled']);
    }

    /** @return array<string, mixed> */
    private function validateCorrectedResearchResponse(array $response): array
    {
        $normalized = ($this->responseNormalizer ?? app(ProductResearchResponseNormalizer::class))
            ->normalize($response);

        $data = Validator::make($normalized, [
            'status' => ['required', 'in:found,not_found,unresolved'],
            'title' => ['nullable', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            'product_type' => ['nullable', 'in:laptop,desktop,component,other'],
            'category' => ['nullable', 'string', Rule::in(app(CatalogMap::class)->slugs())],
            'color' => ['nullable', 'string', 'max:255'],
            'condition' => ['sometimes', 'required', Rule::in(ProductCondition::VALUES)],
            'description' => ['nullable', 'string', 'max:5000'],
            'research_notes' => ['nullable', 'string', 'max:5000'],
            'unconfirmed_operator_codes' => ['sometimes', 'array', 'max:10'],
            'label_code_misread' => ['sometimes', 'nullable', 'array'],
            'label_code_misread.label_code' => ['required_with:label_code_misread', 'string', 'max:100'],
            'label_code_misread.page_code' => ['required_with:label_code_misread', 'string', 'max:100'],
            'label_code_misread.reason' => ['required_with:label_code_misread', 'string', 'max:500'],
            'code_lookup_verdict' => ['sometimes', 'nullable', 'array'],
            'code_lookup_verdict.decision' => ['required_with:code_lookup_verdict', 'in:used,ignored,not_applicable'],
            'code_lookup_verdict.reason' => ['required_with:code_lookup_verdict', 'string', 'max:500'],
            'reference_site_results' => ['sometimes', 'array', 'max:'.ReferenceSites::MAX_HINTS],
            'reference_site_results.*.site' => ['required', 'string', 'max:255'],
            'reference_site_results.*.result' => ['required', 'in:found,not_found,not_applicable'],
            'unconfirmed_operator_codes.*' => ['string', 'max:100'],
            'code_aliases' => ['sometimes', 'array', 'max:6'],
            'code_aliases.*' => ['string', 'max:100'],
            'request_differences' => ['sometimes', 'array', 'max:10'],
            'request_differences.*' => ['array:requirement,requested,found,evidence'],
            'request_differences.*.requirement' => ['required', 'in:color,model,configuration,condition,other'],
            'request_differences.*.requested' => ['required', 'string', 'max:255'],
            'request_differences.*.found' => ['required', 'string', 'max:255'],
            'request_differences.*.evidence' => ['nullable', 'string', 'max:800'],
            'selected_identity' => ['sometimes', 'nullable', 'array:basis,model_scope,observed_model,source_url,source_excerpt,reason'],
            'selected_identity.basis' => ['required_with:selected_identity', 'in:commercial_code,full_model,configured_product'],
            'selected_identity.model_scope' => ['required_with:selected_identity', 'in:single_product,product_family,unknown'],
            'selected_identity.observed_model' => ['required_with:selected_identity', 'string', 'max:255'],
            'selected_identity.source_url' => ['required_with:selected_identity', 'url:http,https', 'max:2048'],
            'selected_identity.source_excerpt' => ['required_with:selected_identity', 'string', 'max:800'],
            'selected_identity.reason' => ['required_with:selected_identity', 'string', 'max:800'],
            'specifications' => ['present', 'array', 'max:100'],
            'specifications.*.key' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9_]+$/'],
            'specifications.*.name' => ['required', 'string', 'max:255'],
            'specifications.*.value' => ['required', 'string', 'max:2000'],
            'specifications.*.group' => ['sometimes', 'nullable', 'array:id,name,name_cs'],
            'specifications.*.source_url' => ['nullable', 'url:http,https', 'max:2048'],
            'specifications.*.source_excerpt' => ['nullable', 'string', 'max:800'],
            ...ProductTextEvidenceContract::rules('specification_evidence', optional: true),
            'sources' => ['present', 'array', 'max:'.ProductResearchAgent::MAX_SOURCES],
            'sources.*.title' => ['required', 'string', 'max:500'],
            'sources.*.url' => ['required', 'url:http,https', 'max:2048'],
            'sources.*.type' => ['nullable', 'in:manufacturer,retailer,marketplace,review,database,web'],
            'sources.*.roles' => ['sometimes', 'required', 'array', 'min:1', 'max:3'],
            'sources.*.roles.*' => ['required', Rule::in(ResearchSourceRoles::VALUES)],
            'sources.*.applicability_reason' => ['sometimes', 'required', 'string', 'max:800'],
            'sources.*.image_urls' => ['present', 'array', 'max:10'],
            'sources.*.image_urls.*' => ['url:http,https', 'max:2048'],
            'primary_source_url' => ['nullable', 'url:http,https', 'max:2048'],
            'official_source_url' => ['nullable', 'url:http,https', 'max:2048'],
            'image_urls' => ['present', 'array', 'max:10'],
            'image_urls.*' => ['url:http,https', 'max:2048'],
            'confidence' => ['required', 'numeric', 'between:0,1'],
        ])->validate();

        foreach ($data['sources'] as $index => $source) {
            $roles = $source['roles'] ?? [];
            if (in_array('exact_photo', $roles, true) && in_array('compatible_photo_candidate', $roles, true)) {
                throw ValidationException::withMessages(["sources.{$index}.roles" => 'A photo candidate cannot be both exact and a different potentially compatible configuration. Keep the observed source and choose its actual candidate role; neither role verifies the gallery.']);
            }
        }
        // What the operator's reference sites forbid is kept by the server, not left to the prompt:
        // a facts-only site gives no photos, a site only a person opens is not queued at all.
        $referenceSites = app(ReferenceSites::class);
        $personHosts = $referenceSites->personOnlyHosts($data['sources']);
        $data['sources'] = $referenceSites->restrictRoles($data['sources']);
        $data['image_urls'] = array_values(array_filter($data['image_urls'], fn (string $url): bool => $referenceSites->allowsPhotos($url)));

        if ($data['status'] === 'unresolved') {
            // Live #197: the operator's label code was on no page, sibling regional
            // suffixes of the same model were, and three identical "unresolved"
            // answers ended in no draft at all. The repair asks for the closest
            // observed product by name, which the agent's own rules already allow.
            throw ValidationException::withMessages(['selected_identity' => 'Identity/configuration remains unresolved: '
                .($data['research_notes'] ?? 'Explain the concrete missing evidence.')
                .' Retain useful observations and repair only the missing evidence; this is not proof that the product does not exist.'
                .' If the operator\'s code or exact model suffix is on no observed page while a sibling configuration of the same model line is'
                .' (another regional suffix or SKU of the same chassis), that sibling is the closest observed product: return found for it,'
                .' with selected_identity on its page, the operator\'s code in unconfirmed_operator_codes and kept unchanged as their label fact,'
                .' and research_notes naming the sibling taken and why.'
                // Live #215: "Legion 5 15IRX9 Luna Grey" - every page of that model and
                // Lenovo PSREF said Storm Grey, three "unresolved" answers, no draft,
                // and the operator was asked to clarify instead of shown the product.
                .' The same holds for a visible requirement such as a colour name that no page of the observed model shows:'
                .' select the closest observed configuration of that model, keep what the pages show in color and the other fields,'
                .' and list each difference in request_differences with the requested and the found value.'
                // Live #368: the only official page of the Framework Laptop 13 DIY was a refurbished
                // listing; the agent filled request_differences (condition) and still answered unresolved.
                .' An observed offer\'s condition (new, refurbished, used, open box) is the seller\'s offer, not the product\'s identity:'
                .' select the product from that page all the same, keep the condition the operator asked for, and list the difference'
                .' in request_differences with requirement=condition.'
                // Live #317/#323: Framework sells the Laptop 13 only through a configurator, the page
                // offered two processors and said "refurbished", and three honest "unresolved" answers
                // ended in no draft. One chosen configuration is the product; what differs is listed.
                .' A product its maker sells only through a configurator, with no catalog code for the whole machine, is not unresolved either:'
                .' return found for one concrete configuration the page offers (basis=configured_product, model_scope=single_product,'
                .' observed_model the line as the page names it, model the line plus the chosen processor, memory and storage,'
                .' those options in specifications as installed values), and put what the page says about condition or what is not'
                .' included (refurbished only, memory not included) into request_differences and research_notes.'
                // Live #872: «CH SN530 / 560 SSD 1TB 512GB» on two pages, and a 512GB drive nobody could name.
                .' A part the observed pages sell in several sizes, without a code of its own, is not unresolved: return found for the line'
                .' in the size the operator asked for (basis=full_model, model the line plus that size, source_excerpt naming both,'
                .' the size in specifications).'
                .' Keep unresolved only when no concrete product of the requested model was observed at all.']);
        }

        if ($data['status'] === 'found') {
            $sources = app(ProductSourcePriority::class)->sortSources($data['sources'], $data['brand'] ?? null);
            // A page on a site only a person opens was dropped above: the agent is
            // told that cause, not a false «no source» (audit 2026-11-04, C3).
            if ($personHosts !== [] && $this->primarySource($sources) === null) {
                throw ValidationException::withMessages(['sources' => 'The page(s) on '.implode(', ', $personHosts)
                    .' belong to reference sites only a person opens: the bot never uses them as a source or a photo page (the operator gets their links).'
                    .' Keep the facts you read there as specifications with their source_url, and name a page the bot can open that shows this exact product (a shop, the maker, a database record) as the source;'
                    .' with none observed, answer unresolved and say so in research_notes.']);
            }
            Validator::make($data, [
                'title' => ['required', 'string'],
                'sources' => ['required', 'array', 'min:1'],
                'primary_source_url' => ['required', 'url:http,https'],
            ])->validate();
            Validator::make(['primary_source' => $this->primarySource($sources)], [
                'primary_source' => ['required', 'array'],
            ], ['primary_source.required' => 'The found result has no unblocked source that identifies the exact product. Keep observed URLs and facts and add the page or record that shows this exact product; do not invent or relabel its source type.'])->validate();

            // One placement rule for the search and the approval (decision of 2026-11-25): what the
            // server settled instead of the agent is kept with the draft and shown on its card.
            $placement = app(CatalogPlacement::class)->place($data['product_type'] ?? null, $data['category'] ?? null);
            $guard = app(ProductResearchConfigurationGuard::class);
            $issues = $guard->issues($data, trim($this->query.' '.(string) ($this->searchRequest['text'] ?? '').' '.(string) $this->update->text), $this->typedByOperator());
            $barcode = $guard->barcodeConflict($data, $this->codeEntries, $this->typedByOperator());
            if ($barcode !== null && ! $this->barcodeAsked && ! app(ProductSearchCostBudget::class)->exceeded($this->update->id)
                && app(ProductSearchTimeBudget::class)->canStart($this->update->id, 30)) {
                $this->barcodeAsked = true;
                $issues[] = ProductResearchConfigurationGuard::barcodeQuestion($barcode);
            } elseif ($barcode !== null) {
                // Asked once and answered the same, or nothing is left to ask with: a card that says whose barcode it is
                // serves the operator better than a search that ends in nothing.
                $data['request_differences'] = [...array_slice((array) ($data['request_differences'] ?? []), 0, 9), ['requirement' => 'model',
                    'requested' => mb_substr($barcode['barcode'].' ('.($barcode['source'] ?? '').': '.($barcode['title'] ?? '').')', 0, 255),
                    'found' => mb_substr((string) $data['title'], 0, 255), 'evidence' => null]];
            }
            if ($placement->problem() !== null) {
                $issues[] = $placement->problem();
            }
            if ($issues !== []) {
                // These failures share the same retained response, budget and
                // cancellation-aware recovery as transport/schema failures.
                throw ValidationException::withMessages(['configuration' => $issues]);
            }
            $data['category'] = $placement->slug();
            $data['category_placement'] = $placement->record();
        }

        return $data;
    }

    /**
     * The official datasheet of the selected product, offered as the first
     * photo candidate - only when its code matches what research selected.
     * Photo applicability and Vision still judge every frame; a mismatch or a
     * database failure leaves the ordinary sources exactly as they were.
     *
     * @return array{source: array<string, mixed>, specification_text: string}|null
     */
    /**
     * The selected product's own codes, with the regional suffix dropped as a second form (AA3B6UA#ABA, AA3B6UA).
     *
     * @return list<string>
     */
    private function selectedCodes(array $data): array
    {
        return collect($data['specifications'] ?? [])->whereIn('key', ['sku', 'mpn', 'part_number', 'product_code'])->pluck('value')
            ->push($data['model'] ?? null)->filter(fn (mixed $code): bool => is_string($code) && trim($code) !== '')
            ->map(fn (string $code): string => trim($code))
            ->flatMap(fn (string $code): array => str_contains($code, '#') ? [$code, trim((string) strstr($code, '#', true))] : [$code])
            ->filter()->unique()->values()->all();
    }

    private function officialGallery(ProductCodeLookup $lookup, array $data, array $queryGtins): ?array
    {
        $specs = collect($data['specifications'] ?? []);
        // The operator's own code leads even in a row the agent named itself (label_code,
        // live #157); a barcode among them is asked as a barcode below.
        $codes = $specs->whereIn('key', ['sku', 'mpn', 'part_number', 'product_code', 'label_code'])->pluck('value')
            ->push($data['model'] ?? null)->merge((array) ($data['unconfirmed_operator_codes'] ?? []))
            ->filter(fn (mixed $code): bool => is_string($code) && trim($code) !== '' && ! ctype_digit(trim($code)))
            ->map(fn (string $code): string => trim($code))
            // The datasheet's code has no localisation suffix (AA3B6UA#ABA → AA3B6UA).
            ->flatMap(fn (string $code): array => str_contains($code, '#') ? [$code, trim((string) strstr($code, '#', true))] : [$code])
            ->filter()->unique()->values()->all();
        $gtins = $specs->whereIn('key', ['ean', 'upc', 'gtin', 'gtin13', 'ean13'])->pluck('value')
            ->map(fn (mixed $code): string => preg_replace('/\D/', '', (string) $code))
            ->filter(fn (string $code): bool => ProductCodeLookup::validGtin($code))->merge($queryGtins)->unique()->values()->all();
        $normal = static fn (string $code): string => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
        // A datasheet found by asking with the selected code is that code's datasheet,
        // even when Icecat files it under another part number (live #456: ASUS model
        // GA403UV-G14.R94060 → part 90NR0I02-M003W0, seven photos missed).
        // The datasheet's own title must name that code too.
        $samePart = fn (array $result): bool => in_array($normal((string) ($result['part_number'] ?? '')), array_map($normal, $codes), true)
            || (filled($result['queried_part'] ?? null) && in_array($normal((string) $result['queried_part']), array_map($normal, $codes), true)
                && str_contains($normal((string) ($result['title'] ?? '')), $normal((string) $result['queried_part'])));
        $sameGtin = fn (array $result): bool => array_intersect(array_map(fn ($gtin) => ltrim((string) $gtin, '0'), (array) ($result['gtins'] ?? [])),
            array_map(fn ($gtin) => ltrim((string) $gtin, '0'), $gtins)) !== [];
        $matches = fn (array $result): bool => $samePart($result) || $sameGtin($result);
        // Icecat files a part under one exact code (MZVLQ512HBLU-00B00, not -00B or -00BH1,
        // checked live 2026-11-06). Other codes of the part come from what the agent saw;
        // such a record goes the way of one found by name: its photos are checked like any page's.
        $aliases = collect((array) ($data['code_aliases'] ?? []))->push($data['selected_identity']['observed_model'] ?? null)
            ->filter(fn (mixed $code): bool => is_string($code) && trim($code) !== '')->map(fn (string $code): string => trim($code))
            ->reject(fn (string $code): bool => in_array($normal($code), array_map($normal, $codes), true))
            ->unique()->values()->all();
        $byAlias = fn (array $result): bool => array_intersect(
            [$normal((string) ($result['part_number'] ?? '')), $normal((string) ($result['queried_part'] ?? ''))], array_map($normal, $aliases)) !== [];
        // A datasheet the research found by name on the catalogue's own site: its page sits
        // behind a bot check, its number is in the address, and the record is read by that
        // number through the API (operator, 2026-10-30: Icecat first for a name without a code).
        $pageIds = collect($data['sources'] ?? [])
            ->map(fn (array $source): ?string => ProductCodeLookup::icecatIdFromUrl((string) ($source['url'] ?? '')))
            ->filter()->unique()->take(2)->values()->all();
        try {
            $found = collect($lookup->lookup($gtins, $data['brand'] ?? null, [...$codes, ...$aliases], $this->update->id, 'official_gallery'))
                ->filter(fn (array $result): bool => $result['source'] === 'icecat' && $result['found'] && ($result['page_url'] ?? null) !== null);
            foreach ($pageIds as $pageId) {
                $byNumber = $lookup->icecatById($pageId, $this->update->id, 'official_gallery');
                if ($byNumber['found'] && ($byNumber['page_url'] ?? null) !== null) {
                    $found->push($byNumber);
                }
            }
            // The selected part number is the strongest tie. A barcode may belong to
            // another product, so the part code still gets its own look first.
            $match = $found->first($samePart);
            if ($match === null && $found->isNotEmpty() && filled($data['brand'] ?? null)) {
                foreach (array_slice($codes, 0, 3) as $part) {
                    $result = $lookup->icecat(null, (string) $data['brand'], $part, $this->update->id, 'official_gallery');
                    if ($result['found'] && ($result['page_url'] ?? null) !== null && $samePart($result)) {
                        $match = $result;
                        break;
                    }
                }
            }
            $match ??= $found->first($sameGtin) ?? $found->first();
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
        if ($match === null) {
            return null;
        }
        $sameCode = $matches($match);
        // A record the research itself listed that names the selected brand and model is
        // the agent's own identification: its gallery is offered first, and its photos are
        // checked like any page's, not as a code-confirmed record.
        $namedByResearch = ! $sameCode && ($byAlias($match) || (in_array((string) ($match['icecat_id'] ?? ''), $pageIds, true)
            && $this->recordNamesSelectedProduct($match, $data)));
        $images = collect($match['images'])->filter(fn (array $image): bool => $image['width'] >= 700 || $image['width'] === 0)
            ->pluck('url')->values()->all();
        app(ProductSourceAttemptRecorder::class)->record(['telegram_update_id' => $this->update->id,
            'product_url' => $match['page_url'], 'actor' => 'server', 'phase' => 'code_lookup', 'action' => 'offer_official_gallery',
            'status' => ($sameCode || $namedByResearch) && $images !== [] ? 'completed' : 'skipped',
            'decision' => match (true) {
                ($sameCode || $namedByResearch) && $images === [] => 'no_large_images',
                $sameCode => 'queued_first',
                $namedByResearch => 'queued_first_by_name',
                default => 'code_mismatch',
            },
            'output' => ['part_number' => $match['part_number'], 'gtins' => $match['gtins'], 'images' => count($images), 'selected_codes' => $codes,
                'icecat_id' => $match['icecat_id'] ?? null]]);
        if ((! $sameCode && ! $namedByResearch) || $images === []) {
            return null;
        }

        return ['source' => ['title' => 'Icecat datasheet: '.$match['title'], 'url' => $match['page_url'], 'type' => 'web',
            'image_urls' => $images, 'roles' => ['facts', 'exact_photo'], '_official_gallery' => true,
            'applicability_reason' => $sameCode
                ? 'Official datasheet (Icecat) for the same part number/GTIN as the selected product.'
                : 'Official datasheet (Icecat) the research found by name or by another code of the part; its code is not among the selected product\'s codes, so its photos are checked like any page\'s.',
            // The database record matched by the exact code is this source's identity.
            // Its page may sit behind a bot check: live #14's showed only one, the page
            // look replaced this evidence, and the official gallery lost to 800px shop photos.
            // The provenance mark is what keeps every later page look from doing that again.
            SourceIdentityProvenance::KEY => $sameCode
                ? SourceIdentityProvenance::codeMatch('icecat', [(string) $match['part_number'], ...array_map('strval', (array) $match['gtins'])])
                : SourceIdentityProvenance::catalogRecord('icecat', (string) ($match['icecat_id'] ?? '')),
            '_preflight_identity_evidence' => trim($match['title'].' Part number: '.$match['part_number']
                .' GTIN: '.implode(' ', $match['gtins']))],
            'specification_text' => implode("\n", [$match['title'], ...$match['specifications']]),
            'icecat_id' => (string) ($match['icecat_id'] ?? '')];
    }

    /**
     * The record names the selected brand and the model whole-token: the research's
     * own identification of the product it found by name.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $data
     */
    private function recordNamesSelectedProduct(array $record, array $data): bool
    {
        $model = trim((string) ($data['model'] ?? ''));
        $brand = trim((string) ($data['brand'] ?? ''));
        $title = trim((string) ($record['title'] ?? ''));
        if ($model === '' || $title === '') {
            return false;
        }
        if ($brand !== '' && filled($record['brand'] ?? null)
            && Str::lower(Str::squish($brand)) !== Str::lower(Str::squish((string) $record['brand']))) {
            return false;
        }

        return ProductResearchConfigurationGuard::containsTokens($title, $model);
    }

    /**
     * Researched specifications the catalog product does not have yet, each with the
     * page and quotation it came from.
     *
     * @param  list<array<string, mixed>>  $specifications
     * @return list<array<string, mixed>>
     */
    private function specificationsMissingFrom(Product $product, array $specifications): array
    {
        $known = AttributeValue::query()
            ->where(fn ($query) => $query->where('product_id', $product->id)->orWhereIn('product_variant_id', $product->variants()->pluck('id')))
            ->with('definition:id,key')->get()->pluck('definition.key')->filter()->all();

        return collect($specifications)
            ->filter(fn (mixed $spec): bool => is_array($spec) && filled($spec['source_url'] ?? null) && filled($spec['source_excerpt'] ?? null)
                && ! in_array($spec['key'] ?? null, $known, true))
            ->map(fn (array $spec): array => array_intersect_key($spec, array_flip(['key', 'name', 'value', 'source_url', 'source_excerpt'])))
            ->take(40)->values()->all();
    }

    /**
     * What the operator typed themselves: for a photo, its caption and their correction (the
     * rest of the request is the bot's reading of the label); otherwise the whole request.
     */
    private function typedByOperator(): string
    {
        $payload = (array) ($this->update->payload ?? []);
        // The request the search was started for, when it came from earlier messages.
        $request = (string) ($this->searchRequest['text'] ?? '');
        if (data_get($payload, 'message.photo') === null) {
            return trim($this->query.' '.$request.' '.(string) $this->update->text);
        }

        return trim($request.' '.(string) data_get($payload, 'message.caption', '').' '.(string) data_get($payload, PhotoReadingCheck::PAYLOAD_KEY.'.correction', ''));
    }

    private function primarySource(array $sources): ?array
    {
        $discovery = app(ProductImageCandidateDiscovery::class);

        // web is an unclassified candidate, not a verified retailer. Page and
        // gallery checks still decide applicability; no paid relabel is needed.
        // Preserve the existing classified-source fallback without promoting
        // generic web documents or text-only review/database entries into it.
        $sources = array_values(array_filter($sources, fn (array $source): bool => ResearchSourceRoles::mayIdentifySelectedProduct($source)));

        // A product page is preferred, never required (operator, 2026-10-21): live
        // #629 had only the Icecat datasheet for an old regional SKU, and a card
        // built from it beats "could not confirm". Any source that identifies the
        // exact product may carry the card; the gallery is searched separately.
        return collect($sources)->first(fn (array $source): bool => in_array($source['type'] ?? null, ['manufacturer', 'retailer', 'marketplace', 'web'], true)
            && $discovery->looksLikeHtmlProductPage((string) ($source['url'] ?? '')))
            ?? collect($sources)->first(fn (array $source): bool => in_array($source['type'] ?? null, ['manufacturer', 'retailer', 'marketplace'], true))
            ?? collect($sources)->first(fn (array $source): bool => filled($source['url'] ?? null));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->required()->description(
                'The product exactly as the user described it: brand, model, and the specs/identifiers they '
                .'actually stated. Do not add a model year, generation, suffix, or any other identifying detail '
                .'the user did not mention - an invented detail can steer the downstream search toward the wrong '
                .'product. Do not repeat the same term multiple times or wrap it in quotes. Never add the item\'s '
                .'condition (used, refurbished, open box): the model is searched as for a new item; pass the condition in condition.'
            ),
            'condition' => $schema->string()->enum(ProductCondition::VALUES)->description(
                'The condition the operator named for their item (used, refurbished, open_box), written on the card when it is '
                .'saved. Omit it when they named none: the card is new.'
            ),
            'request_messages' => $schema->array()->items($schema->string())->description(
                'When the product was named in earlier messages of this chat and the current message only adds an instruction '
                .'(search again, where to look, how to treat the condition), copy those earlier messages here exactly as the '
                .'operator wrote them, and the current message too if it also names the product. Omit when the current message '
                .'alone is the request.'
            ),
        ];
    }
}
