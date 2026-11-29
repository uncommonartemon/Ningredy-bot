<?php

namespace App\Services\Ai;

use App\Models\AppSetting;
use App\Models\TelegramChatState;
use Illuminate\Support\Facades\Crypt;
use Throwable;

class AiSettings
{
    public const DEFAULT_MAX_SEARCH_COST_USD = 0.50;

    public const DEFAULT_SEARCH_MAX_SECONDS = 1800;

    public const DEFAULT_SEARCH_RESERVE_SECONDS = 120;

    public const DEFAULT_PRODUCT_RESEARCH_TIMEOUT_SECONDS = 900;

    public const DEFAULT_PRODUCT_RESEARCH_IDLE_TIMEOUT_SECONDS = 90;

    public const DEFAULT_IMAGE_DISCOVERY_TIMEOUT_SECONDS = 180;

    public const DEFAULT_GALLERY_RECIPE_TIMEOUT_SECONDS = 240;

    public const DEFAULT_IMAGE_VISION_TIMEOUT_SECONDS = 90;

    public const DEFAULT_BROWSER_TIMEOUT_SECONDS = 90;

    public const DEFAULT_BROWSER_SCOUT_TIMEOUT_SECONDS = 120;

    public const DEFAULT_GALLERY_TRAINING_MAX_ROUNDS = 3;

    public const DEFAULT_GALLERY_MIN_SUCCESS_COUNT = 3;

    public const DEFAULT_IMAGE_MINIMUM_WIDTH = 700;

    public const DEFAULT_IMAGE_MINIMUM_HEIGHT = 0;

    public const MIN_IMAGE_WIDTH = 100;

    public const MIN_IMAGE_HEIGHT = 0;

    public const MAX_IMAGE_DIMENSION = 4000;

    public const GALLERY_MAX_IMAGE_COUNT = 10;

    public const GALLERY_BROWSER_AUTO = 'auto';

    public const GALLERY_BROWSER_OFF = 'off';

    public const GALLERY_BROWSER_ALWAYS = 'always';

    /** @var array<string, string> */
    public const GALLERY_BROWSER_MODES = [
        self::GALLERY_BROWSER_AUTO => 'Автоматически',
        self::GALLERY_BROWSER_OFF => 'Выключен',
        self::GALLERY_BROWSER_ALWAYS => 'Всегда',
    ];

    /** @var array<string, string> */
    public const IMAGE_MODELS = [
        'gpt-image-2' => 'GPT Image 2 (лучшее качество, по умолчанию)',
        'gpt-image-1-mini' => 'GPT Image 1 Mini (дешевле, ниже качество)',
    ];

    public function __construct(private readonly AiModelCatalog $models) {}

    public function model(): ?string
    {
        $model = AppSetting::valueFor('ai.model');

        return $this->models->has('openai', $model) ? $model : null;
    }

    public function saveModel(?string $model): void
    {
        $selectedModel = $this->models->has('openai', $model) ? $model : null;

        if ($this->model() !== $selectedModel) {
            TelegramChatState::query()->update(['conversation_id' => null]);
        }

        AppSetting::put('ai.model', $selectedModel);
    }

    /**
     * The DB-stored key overrides OPENAI_API_KEY (see AppServiceProvider::boot());
     * returns null when unset so callers fall back to the .env value.
     */
    public function openAiApiKey(): ?string
    {
        $encrypted = AppSetting::valueFor('ai.openai_api_key');

        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (Throwable) {
            return null;
        }
    }

    public function hasStoredOpenAiApiKey(): bool
    {
        return $this->openAiApiKey() !== null;
    }

    public function saveOpenAiApiKey(?string $key): void
    {
        $key = trim((string) $key);

        AppSetting::put('ai.openai_api_key', $key !== '' ? Crypt::encryptString($key) : null);
    }

    /**
     * The Gemini key, stored like the OpenAI one: encrypted in app_settings and
     * overriding GEMINI_API_KEY from .env (see AppServiceProvider::boot()).
     * Null when nothing is stored, so callers fall back to the .env value.
     */
    public function geminiApiKey(): ?string
    {
        try {
            $encrypted = AppSetting::valueFor('ai.gemini_api_key');
        } catch (Throwable) {
            return null;
        }

        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (Throwable) {
            return null;
        }
    }

    public function hasStoredGeminiApiKey(): bool
    {
        return $this->geminiApiKey() !== null;
    }

    public function saveGeminiApiKey(?string $key): void
    {
        $key = trim((string) $key);

        AppSetting::put('ai.gemini_api_key', $key !== '' ? Crypt::encryptString($key) : null);
    }

    /**
     * The key the search uses, read at call time: the stored one, else
     * GEMINI_API_KEY from .env (config/ai.php). Never shown anywhere.
     */
    public function geminiApiKeyInUse(): ?string
    {
        $key = $this->geminiApiKey() ?? config('ai.providers.gemini.key');

        return is_string($key) && trim($key) !== '' ? trim($key) : null;
    }

    /** Where the Gemini key in use comes from: 'admin', 'env', or null when there is none. */
    public function geminiApiKeySource(): ?string
    {
        if ($this->hasStoredGeminiApiKey()) {
            return 'admin';
        }

        return $this->geminiApiKeyInUse() !== null ? 'env' : null;
    }

    /**
     * The operator's switch (decision of 2026-11-27): Google searches of the
     * product pipeline are run by Gemini, everything else stays with OpenAI.
     * On unless explicitly turned off; without a key it changes nothing.
     */
    public function googleSearchByGemini(): bool
    {
        try {
            $value = AppSetting::valueFor('ai.google_search_by_gemini');
        } catch (Throwable) {
            return true;
        }

        return $value === null || filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function saveGoogleSearchByGemini(bool $enabled): void
    {
        AppSetting::put('ai.google_search_by_gemini', $enabled ? '1' : '0');
    }

    /** The Gemini model that runs the searches; the default is in config/services.php (google_search). */
    public function googleSearchModel(): string
    {
        try {
            $model = AppSetting::valueFor('ai.google_search_model');
        } catch (Throwable) {
            $model = null;
        }

        return $this->models->has('gemini', $model)
            ? $model
            : (string) config('services.google_search.model', 'gemini-3.5-flash-lite');
    }

    public function saveGoogleSearchModel(?string $model): void
    {
        AppSetting::put('ai.google_search_model', $this->models->has('gemini', $model) ? $model : null);
    }

    public function imageModel(): ?string
    {
        $model = AppSetting::valueFor('ai.image_model');

        return array_key_exists($model, self::IMAGE_MODELS) ? $model : null;
    }

    public function saveImageModel(?string $model): void
    {
        AppSetting::put('ai.image_model', array_key_exists($model, self::IMAGE_MODELS) ? $model : null);
    }

    public function galleryRecipeTrainingModel(): ?string
    {
        $model = AppSetting::valueFor('ai.gallery_recipe_training_model');

        return $this->models->has('openai', $model) ? $model : null;
    }

    public function saveGalleryRecipeTrainingModel(?string $model): void
    {
        AppSetting::put(
            'ai.gallery_recipe_training_model',
            $this->models->has('openai', $model) ? $model : null,
        );
    }

    /**
     * Card assembly and its text-evidence search, on their own model when
     * set. It is the one step that must quote each value verbatim from a
     * saved page; request #99 on gpt-6-luna paraphrased every quote, all
     * three attempts were refused, and the operator got "search not
     * finished" for a product whose photos were ready. A cheap model can
     * still run everything else.
     */
    public function cardAssemblyModel(): ?string
    {
        $model = AppSetting::valueFor('ai.card_assembly_model');

        return $this->models->has('openai', $model) ? $model : null;
    }

    public function saveCardAssemblyModel(?string $model): void
    {
        AppSetting::put('ai.card_assembly_model', $this->models->has('openai', $model) ? $model : null);
    }

    /**
     * Finishes a card the assembly model could not: a cheap model assembles
     * most cards for a fraction of the price, and the few it cannot get past
     * the quoting check are completed here instead of reaching the operator
     * as "search not finished" (requests #99, #51 on gpt-6-luna).
     */
    /** The stronger model in use: none unless the operator switched it on. */
    public function cardAssemblyFallbackModel(): ?string
    {
        return $this->strongerModelEnabled() ? $this->storedCardAssemblyFallbackModel() : null;
    }

    /** The model picked in the admin, kept even while the switch is off. */
    public function storedCardAssemblyFallbackModel(): ?string
    {
        $model = AppSetting::valueFor('ai.card_assembly_fallback_model');

        return $this->models->has('openai', $model) ? $model : null;
    }

    /**
     * Operator's switch for the stronger, pricier card model (2026-10-20: off,
     * the ordinary model must cope). Off unless explicitly turned on.
     */
    public function strongerModelEnabled(): bool
    {
        $value = AppSetting::valueFor('ai.stronger_model_enabled');

        return $value !== null && filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function saveStrongerModelEnabled(bool $enabled): void
    {
        AppSetting::put('ai.stronger_model_enabled', $enabled ? '1' : '0');
    }

    public function saveCardAssemblyFallbackModel(?string $model): void
    {
        AppSetting::put('ai.card_assembly_fallback_model', $this->models->has('openai', $model) ? $model : null);
    }

    public function maxSearchCostUsd(): float
    {
        $value = AppSetting::valueFor('ai.max_search_cost_usd');

        return is_numeric($value)
            ? max(0.0, (float) $value)
            : (float) config('product-images.max_search_cost_usd', self::DEFAULT_MAX_SEARCH_COST_USD);
    }

    public function saveMaxSearchCostUsd(?float $value): void
    {
        AppSetting::put('ai.max_search_cost_usd', $value !== null ? (string) max(0.0, $value) : null);
    }

    public function fallbackSourcesEnabled(): bool
    {
        $value = AppSetting::valueFor('ai.fallback_sources_enabled');

        return $value === null
            ? true
            : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function saveFallbackSourcesEnabled(bool $enabled): void
    {
        AppSetting::put('ai.fallback_sources_enabled', $enabled ? '1' : '0');
    }

    /**
     * The AI preflight's static_sufficient verdict is an estimate from raw
     * DOM markup (thumbnails/size-variants can inflate it - see the smarty.cz
     * "8 predicted, 3 real" case), not a verified count. When true, a
     * static_sufficient verdict that also reports a real gallery
     * (gallery_likely) is overridden into training a real, reusable
     * Playwright recipe instead of trusting the estimate - slower and
     * costlier per search, but the recipe is saved for reuse and the final
     * count is Vision-verified rather than guessed. Explicit user tradeoff
     * (2026-08-06); defaults to true.
     */
    public function galleryPreferPlaywrightFirst(): bool
    {
        $value = AppSetting::valueFor('ai.gallery_prefer_playwright_first');

        return $value === null
            ? true
            : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Off by default: this gates the trainer agent's write tools
     * (AbandonGalleryTrainingAttempt, FlagDomainRecipeNote) - a tool the
     * model never sees can never be called, so this is the cheapest point
     * to roll the capability out gradually and to disable it instantly,
     * without a deploy, if it starts making bad calls.
     */
    public function galleryAgentWriteToolsEnabled(): bool
    {
        $value = AppSetting::valueFor('ai.gallery_agent_write_tools_enabled');

        return $value === null
            ? false
            : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function saveGalleryAgentWriteToolsEnabled(bool $enabled): void
    {
        AppSetting::put('ai.gallery_agent_write_tools_enabled', $enabled ? '1' : '0');
    }

    /**
     * Which country web search is told to search from, or null for no hint at
     * all. Both search agents used to carry a hardcoded 'US', which is why the
     * candidate lists filled with the same handful of American retailers - the
     * ones that then block by IP reputation - while European shops that would
     * have answered were never surfaced. Where a shop is has never been a
     * reason to reject it here: the only language rule is about text visible
     * inside the photographs, and Vision enforces that separately.
     */
    public function productSearchCountry(): ?string
    {
        try {
            $value = trim((string) AppSetting::valueFor('ai.product_search_country'));
        } catch (Throwable) {
            // Building an agent must not depend on the settings table being
            // reachable - no hint is the safe answer, and it is the default.
            return null;
        }

        return $value === '' ? null : strtoupper(substr($value, 0, 2));
    }

    public function saveProductSearchCountry(?string $country): void
    {
        AppSetting::put('ai.product_search_country', strtoupper(trim((string) $country)));
    }

    /** A single photo with a neutral caption is read first, and its reader - seeing the caption and the picture - says whether it is a search or the operator's own product. */
    public const string PHOTO_CAPTION_LABEL = 'label';

    /** A single photo with a neutral caption is the operator's own product (the rule before module 71). */
    public const string PHOTO_CAPTION_MANUAL = 'manual';

    /** A single photo with a neutral caption is always a search. */
    public const string PHOTO_CAPTION_SEARCH = 'search';

    public const array PHOTO_CAPTION_ROUTINGS = [self::PHOTO_CAPTION_LABEL, self::PHOTO_CAPTION_MANUAL, self::PHOTO_CAPTION_SEARCH];

    /**
     * What a single photo with a caption that neither asks for a search nor refuses
     * one means (module 71, the colleague's #140: a label photo with two words of
     * caption became an empty manual card). An explicit «не ищи» or /add in the
     * caption always means the operator's own product, whatever this says.
     */
    public function photoCaptionRouting(): string
    {
        try {
            $value = trim((string) AppSetting::valueFor('telegram.photo_caption_routing'));
        } catch (Throwable) {
            return self::PHOTO_CAPTION_LABEL;
        }

        return in_array($value, self::PHOTO_CAPTION_ROUTINGS, true) ? $value : self::PHOTO_CAPTION_LABEL;
    }

    public function savePhotoCaptionRouting(?string $routing): void
    {
        AppSetting::put('telegram.photo_caption_routing', in_array($routing, self::PHOTO_CAPTION_ROUTINGS, true) ? $routing : null);
    }

    /** The operator checks every reading of a photo before the search (decision of 2026-11-13). */
    public const string PHOTO_CHECK_ALWAYS = 'always';

    /** Only a reading the reader itself doubts: a character it marked or a confidence under 0.8. */
    public const string PHOTO_CHECK_UNSURE = 'unsure';

    /** No question: the reading goes straight to the search, as before module 107. */
    public const string PHOTO_CHECK_NEVER = 'never';

    public const array PHOTO_CHECKS = [self::PHOTO_CHECK_ALWAYS, self::PHOTO_CHECK_UNSURE, self::PHOTO_CHECK_NEVER];

    /**
     * When the operator is asked whether a photo was read right. «Always» by default: the
     * colleague's #333 was read with one wrong code at confidence 0.99 and no doubtful
     * character, so asking only when the reader doubts would have missed it.
     */
    public function photoReadingCheck(): string
    {
        try {
            $value = trim((string) AppSetting::valueFor('telegram.photo_reading_check'));
        } catch (Throwable) {
            $value = '';
        }
        if (in_array($value, self::PHOTO_CHECKS, true)) {
            return $value;
        }
        $default = (string) config('services.telegram_photo.reading_check', self::PHOTO_CHECK_ALWAYS);

        return in_array($default, self::PHOTO_CHECKS, true) ? $default : self::PHOTO_CHECK_ALWAYS;
    }

    public function savePhotoReadingCheck(?string $check): void
    {
        AppSetting::put('telegram.photo_reading_check', in_array($check, self::PHOTO_CHECKS, true) ? $check : null);
    }

    /**
     * On by default: a fast literal text match (ProductIdentityMatcher)
     * rejects an exact source whose page wording lists the same model/SKU in
     * a different word order than requested - see the real B&H Photo Video
     * case (2026-08-26) where this cost a search its actual gallery. This
     * agent is called only for that narrow grey zone (the literal check
     * already failed to confirm), not for every candidate, so the cost is
     * bounded to the rare ambiguous case rather than every search.
     */
    public function sourceIdentityAgentEnabled(): bool
    {
        $value = AppSetting::valueFor('ai.source_identity_agent_enabled');

        return $value === null
            ? true
            : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function saveSourceIdentityAgentEnabled(bool $enabled): void
    {
        AppSetting::put('ai.source_identity_agent_enabled', $enabled ? '1' : '0');
    }

    /**
     * Administrative pause, never permission to publish an unverified card.
     * ResearchProduct checks this before buying research/gallery work.
     * Already verified cards and ordinary catalog reads remain available.
     */
    public function specificationReconciliationEnabled(): bool
    {
        $value = AppSetting::valueFor('ai.specification_reconciliation_enabled');

        return $value === null
            ? true
            : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function saveSpecificationReconciliationEnabled(bool $enabled): void
    {
        AppSetting::put('ai.specification_reconciliation_enabled', $enabled ? '1' : '0');
    }

    public function saveGalleryPreferPlaywrightFirst(bool $enabled): void
    {
        AppSetting::put('ai.gallery_prefer_playwright_first', $enabled ? '1' : '0');
    }

    /**
     * Whether the browser runs without a window.
     *
     * A visible browser is harder for a shop to detect - headless has no
     * window, no plugins and a different rendering path, and that is readable
     * from the page - so this is a real trade rather than a preference. It
     * lives in the panel because it is the kind of thing an operator wants to
     * flip while watching a domain misbehave, not something to redeploy for.
     */
    public function browserHeadless(): bool
    {
        $value = AppSetting::valueFor('ai.browser_headless');

        return $value === null
            ? true
            : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function saveBrowserHeadless(bool $headless): void
    {
        AppSetting::put('ai.browser_headless', $headless ? '1' : '0');
    }

    public function searchMaxSeconds(): int
    {
        return $this->integerSetting(
            'ai.search_max_seconds',
            (int) config('product-images.search_timing.max_seconds', self::DEFAULT_SEARCH_MAX_SECONDS),
            300,
            1800,
        );
    }

    public function saveSearchMaxSeconds(?int $seconds): void
    {
        $this->saveIntegerSetting('ai.search_max_seconds', $seconds, 300, 1800);
    }

    public function searchReserveSeconds(): int
    {
        return $this->integerSetting(
            'ai.search_reserve_seconds',
            (int) config('product-images.search_timing.reserve_seconds', self::DEFAULT_SEARCH_RESERVE_SECONDS),
            30,
            300,
        );
    }

    public function saveSearchReserveSeconds(?int $seconds): void
    {
        $this->saveIntegerSetting('ai.search_reserve_seconds', $seconds, 30, 300);
    }

    public function productResearchTimeoutSeconds(): int
    {
        return $this->integerSetting(
            'ai.product_research_timeout_seconds',
            (int) config('product-images.search_timing.product_research_timeout_seconds', self::DEFAULT_PRODUCT_RESEARCH_TIMEOUT_SECONDS),
            60,
            900,
        );
    }

    public function saveProductResearchTimeoutSeconds(?int $seconds): void
    {
        $this->saveIntegerSetting('ai.product_research_timeout_seconds', $seconds, 60, 900);
    }

    public function productResearchIdleTimeoutSeconds(): int
    {
        return $this->integerSetting(
            'ai.product_research_idle_timeout_seconds',
            (int) config('product-images.search_timing.product_research_idle_timeout_seconds', self::DEFAULT_PRODUCT_RESEARCH_IDLE_TIMEOUT_SECONDS),
            30,
            180,
        );
    }

    public function saveProductResearchIdleTimeoutSeconds(?int $seconds): void
    {
        $this->saveIntegerSetting('ai.product_research_idle_timeout_seconds', $seconds, 30, 180);
    }

    public function imageDiscoveryTimeoutSeconds(): int
    {
        return $this->integerSetting(
            'ai.image_discovery_timeout_seconds',
            (int) config('product-images.search_timing.image_discovery_timeout_seconds', self::DEFAULT_IMAGE_DISCOVERY_TIMEOUT_SECONDS),
            30,
            300,
        );
    }

    public function saveImageDiscoveryTimeoutSeconds(?int $seconds): void
    {
        $this->saveIntegerSetting('ai.image_discovery_timeout_seconds', $seconds, 30, 300);
    }

    public function galleryRecipeTimeoutSeconds(): int
    {
        return $this->integerSetting(
            'ai.gallery_recipe_timeout_seconds',
            (int) config('product-images.search_timing.gallery_recipe_timeout_seconds', self::DEFAULT_GALLERY_RECIPE_TIMEOUT_SECONDS),
            30,
            600,
        );
    }

    public function saveGalleryRecipeTimeoutSeconds(?int $seconds): void
    {
        $this->saveIntegerSetting('ai.gallery_recipe_timeout_seconds', $seconds, 30, 600);
    }

    public function imageVisionTimeoutSeconds(): int
    {
        return $this->integerSetting(
            'ai.image_vision_timeout_seconds',
            (int) config('product-images.search_timing.image_vision_timeout_seconds', self::DEFAULT_IMAGE_VISION_TIMEOUT_SECONDS),
            15,
            180,
        );
    }

    public function saveImageVisionTimeoutSeconds(?int $seconds): void
    {
        $this->saveIntegerSetting('ai.image_vision_timeout_seconds', $seconds, 15, 180);
    }

    public function browserTimeoutSeconds(): int
    {
        return $this->integerSetting(
            'ai.browser_timeout_seconds',
            (int) config('product-images.search_timing.browser_timeout_seconds', self::DEFAULT_BROWSER_TIMEOUT_SECONDS),
            15,
            300,
        );
    }

    public function saveBrowserTimeoutSeconds(?int $seconds): void
    {
        $this->saveIntegerSetting('ai.browser_timeout_seconds', $seconds, 15, 300);
    }

    public function browserScoutTimeoutSeconds(): int
    {
        return $this->integerSetting(
            'ai.browser_scout_timeout_seconds',
            (int) config('product-images.search_timing.browser_scout_timeout_seconds', self::DEFAULT_BROWSER_SCOUT_TIMEOUT_SECONDS),
            15,
            300,
        );
    }

    public function saveBrowserScoutTimeoutSeconds(?int $seconds): void
    {
        $this->saveIntegerSetting('ai.browser_scout_timeout_seconds', $seconds, 15, 300);
    }

    /**
     * Only a safety cap now, not the everyday operating limit - training
     * keeps going, bounded by the money/time budget, whenever cost can be
     * measured for this search (see ProductGalleryRecipeTrainer::train()).
     * This value is used only when it genuinely can't be (tests, no
     * telegram_update_id, no configured price for the model, or the budget
     * itself disabled).
     */
    public function galleryTrainingMaxRounds(): int
    {
        return $this->integerSetting(
            'ai.gallery_training_max_rounds',
            (int) config('product-images.browser_fallback.training_max_rounds', self::DEFAULT_GALLERY_TRAINING_MAX_ROUNDS),
            1,
            12,
        );
    }

    public function saveGalleryTrainingMaxRounds(?int $rounds): void
    {
        $this->saveIntegerSetting('ai.gallery_training_max_rounds', $rounds, 1, 12);
    }

    public function galleryMinSuccessCount(): int
    {
        return $this->integerSetting(
            'ai.gallery_min_success_count',
            self::DEFAULT_GALLERY_MIN_SUCCESS_COUNT,
            1,
            self::GALLERY_MAX_IMAGE_COUNT,
        );
    }

    public function saveGalleryMinSuccessCount(?int $count): void
    {
        $this->saveIntegerSetting('ai.gallery_min_success_count', $count, 1, self::GALLERY_MAX_IMAGE_COUNT);
    }

    public function imageMinimumWidth(): int
    {
        $legacyMinimum = AppSetting::valueFor('ai.image_minimum_side');

        return $this->integerSetting(
            'ai.image_minimum_width',
            is_numeric($legacyMinimum)
                ? (int) $legacyMinimum
                : (int) config('product-images.minimum_width', self::DEFAULT_IMAGE_MINIMUM_WIDTH),
            self::MIN_IMAGE_WIDTH,
            self::MAX_IMAGE_DIMENSION,
        );
    }

    public function saveImageMinimumWidth(?int $pixels): void
    {
        $this->saveIntegerSetting(
            'ai.image_minimum_width',
            $pixels,
            self::MIN_IMAGE_WIDTH,
            self::MAX_IMAGE_DIMENSION,
        );
    }

    public function imageMinimumHeight(): int
    {
        return $this->integerSetting(
            'ai.image_minimum_height',
            (int) config('product-images.minimum_height', self::DEFAULT_IMAGE_MINIMUM_HEIGHT),
            self::MIN_IMAGE_HEIGHT,
            self::MAX_IMAGE_DIMENSION,
        );
    }

    public function saveImageMinimumHeight(?int $pixels): void
    {
        $this->saveIntegerSetting(
            'ai.image_minimum_height',
            $pixels,
            self::MIN_IMAGE_HEIGHT,
            self::MAX_IMAGE_DIMENSION,
        );
    }

    public function galleryBrowserMode(): string
    {
        $mode = AppSetting::valueFor('ai.gallery_browser_mode', self::GALLERY_BROWSER_AUTO);

        return array_key_exists($mode, self::GALLERY_BROWSER_MODES)
            ? $mode
            : self::GALLERY_BROWSER_AUTO;
    }

    public function saveGalleryBrowserMode(?string $mode): void
    {
        AppSetting::put(
            'ai.gallery_browser_mode',
            array_key_exists($mode, self::GALLERY_BROWSER_MODES)
                ? $mode
                : self::GALLERY_BROWSER_AUTO,
        );
    }

    /**
     * Who does a role. Every role is OpenAI's except the Google search of the
     * product pipeline, which is Gemini's while the switch is on and a key
     * exists; otherwise the agents search with OpenAI's own web search, as
     * before the switch.
     */
    public function providerFor(string $role): string
    {
        if ($role === 'google_search') {
            return $this->googleSearchByGemini() && $this->geminiApiKeySource() !== null ? 'gemini' : 'openai';
        }

        return 'openai';
    }

    public function modelFor(string $role): string
    {
        if ($role === 'google_search') {
            return $this->providerFor($role) === 'gemini' ? $this->googleSearchModel() : $this->modelFor('product_research');
        }

        if ($role === 'image_upscale') {
            return $this->imageModel() ?: (string) config('services.image_upscale.model');
        }

        if ($role === 'gallery_recipe_training') {
            return $this->galleryRecipeTrainingModel()
                ?: (string) config('services.gallery_recipe_training.model', 'gpt-5.4');
        }

        if ($role === 'product_specification_reconciliation' && $this->cardAssemblyModel() !== null) {
            return $this->cardAssemblyModel();
        }

        // The admin's global chat-model override must never apply to a
        // fundamentally different model family (voice transcription).
        if ($role === 'voice_transcription') {
            return (string) config("services.{$role}.model");
        }

        return $this->model() ?: (string) config("services.{$role}.model");
    }

    private function integerSetting(string $key, int $default, int $min, int $max): int
    {
        $value = AppSetting::valueFor($key);

        return is_numeric($value)
            ? max($min, min($max, (int) $value))
            : max($min, min($max, $default));
    }

    private function saveIntegerSetting(string $key, ?int $value, int $min, int $max): void
    {
        AppSetting::put($key, $value === null ? null : (string) max($min, min($max, $value)));
    }
}
