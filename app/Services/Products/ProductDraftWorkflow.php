<?php

namespace App\Services\Products;

use App\Exceptions\LowResolutionDraftMediaException;
use App\Exceptions\MissingDraftMediaException;
use App\Exceptions\UnreconciledDraftSpecificationsException;
use App\Exceptions\UnverifiedDraftMediaException;
use App\Jobs\ChooseCardHighlights;
use App\Jobs\FileCharacteristicValues;
use App\Jobs\ProposeFormAdditions;
use App\Jobs\StoreProductImages;
use App\Jobs\TranslateProductText;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Ai\AiSettings;
use App\Services\Catalog\AttributeDictionary;
use App\Services\Catalog\AttributeKeeper;
use App\Services\Catalog\CatalogPlacement;
use App\Services\Catalog\CategoryStandard;
use App\Services\Catalog\Measure;
use App\Services\Catalog\RepeatedColumns;
use App\Services\Catalog\TextValue;
use App\Services\Telegram\TelegramCatalogDraftMedia;
use App\Services\Telegram\TelegramCatalogEditor;
use Database\Seeders\StarterCatalogSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductDraftWorkflow
{
    /** @var list<array{definition_id: int, value: string, unit: ?string, variant_id: ?int}> what the strict mode held back from the product being written */
    private array $heldBack = [];

    /** @var array<string, string> characteristics the last write left out because they repeat a column and say otherwise: key => why */
    private array $refused = [];

    private const FILTERABLE_ATTRIBUTE_KEYS = [
        'cpu', 'gpu', 'ram', 'storage', 'display', 'screen_size', 'refresh_rate',
    ];

    public function __construct(
        private readonly ProductPublicDescription $publicDescription,
        private readonly AiSettings $settings,
    ) {}

    public function approve(
        ProductDraft $draft,
        ?User $reviewer = null,
        ?string $telegramReviewerId = null,
        bool $acceptUnreconciled = false,
    ): Product {
        $verdicts = $this->dictionaryVerdicts($draft, $acceptUnreconciled);
        try {
            return $this->doApprove($draft, $reviewer, $telegramReviewerId, $acceptUnreconciled, $verdicts);
        } catch (UniqueConstraintViolationException) {
            // Two approvals for the same product raced (near-simultaneous
            // double-click/retry): the other one committed first, so
            // canonical_key now exists. Retry once; the shared identity
            // lookup now sees the committed product and its variant.
            return $this->doApprove($draft, $reviewer, $telegramReviewerId, $acceptUnreconciled, $verdicts);
        }
    }

    /**
     * The dictionary keeper's word on the card's characteristics the dictionary does not know,
     * asked before the approval's transaction so a model call never holds the database. A draft
     * the approval would refuse asks nothing: the approval names the refusal itself.
     *
     * @return array<string, array{decision: string, key: string, name: ?string, group: ?array, remember: bool}>
     */
    private function dictionaryVerdicts(ProductDraft $draft, bool $acceptUnreconciled): array
    {
        $draft = ProductDraft::query()->find($draft->id);
        if ($draft === null) {
            return [];
        }
        try {
            $this->assertReadyForApproval($draft, $acceptUnreconciled);
        } catch (\Throwable) {
            return [];
        }
        $category = filled($draft->category) ? Category::query()->where('slug', $draft->category)->first() : null;

        return app(AttributeKeeper::class)->settle($this->dictionaryRows($draft->specifications ?? []),
            $draft->title, $category, $draft->telegram_update_id);
    }

    /**
     * The card's characteristics as the dictionary reads them, each under the key it came with.
     *
     * @return list<array{index: int|string, key: string, name: string, value: string}>
     */
    private function dictionaryRows(array $specifications): array
    {
        $rows = [];
        foreach ($specifications as $index => $specification) {
            $value = is_array($specification) ? ($specification['value'] ?? null) : null;
            if (! is_scalar($value) || blank((string) $value)) {
                continue;
            }
            $label = (string) ($specification['name'] ?? $specification['label'] ?? (is_string($index) ? $index : ''));
            $supplied = $specification['key'] ?? null;
            $key = is_string($supplied) && preg_match('/^[a-z0-9_-]+$/', $supplied) === 1 ? $supplied : $this->canonicalAttributeKey($label);
            // The condition is never a characteristic (decision of 2026-12-19): no model is asked what to call it.
            if ($key === RepeatedColumns::CONDITION) {
                continue;
            }
            $rows[] = ['index' => $index, 'name' => $label, 'value' => (string) $value, 'key' => $key];
        }

        return $rows;
    }

    /**
     * The card's specifications under the dictionary's keys, and its translations to match. The
     * draft itself keeps the keys it was researched with.
     *
     * @param  array<string, array<string, array{name: string, value: string}>>  $translations  locale => key => name/value
     * @return array{0: array, 1: array, 2: array<string, string>} specifications, translations, renamed keys
     */
    private function underDictionaryKeys(array $specifications, array $translations, array $verdicts): array
    {
        $rows = $this->dictionaryRows($specifications);
        $places = app(AttributeDictionary::class)->place($rows, $verdicts);
        $renamed = [];
        foreach ($rows as $row) {
            $place = $places[$row['index']];
            $specification = $specifications[$row['index']];
            $specification['key'] = $place['key'];
            if ($place['name'] !== null) {
                $specification['name'] = $place['name'];
            }
            if ($place['group'] !== null) {
                $specification['group'] = $place['group'];
            }
            if ($place['remember'] !== []) {
                $specification['_remember'] = $place['remember'];
            }
            $specifications[$row['index']] = $specification;
            if ($place['key'] !== $row['key']) {
                $renamed[$row['key']] = $place['key'];
            }
        }
        foreach ($translations as $locale => $items) {
            foreach ($renamed as $from => $to) {
                if (isset($items[$from]) && ! isset($items[$to])) {
                    $items[$to] = $items[$from];
                }
                unset($items[$from]);
            }
            $translations[$locale] = $items;
        }

        return [$specifications, $translations, $renamed];
    }

    /**
     * Specifications added to a published product (the assistant's «допиши в
     * товар», operator 2026-11-02): written the way an approved card writes them,
     * shared by the product's configurations unless the key belongs to one.
     * Leaving out what the product already has is the caller's decision.
     *
     * A configuration named by the operator («для версии 1 ТБ») takes every value
     * as its own (audit 2026-11-04, C5).
     *
     * @param  list<array{key: string, name: string, value: string}>  $specifications
     */
    public function addSpecifications(Product $product, array $specifications, ?ProductVariant $configuration = null): array
    {
        $variant = $configuration ?? $product->defaultVariant()->first() ?? $product->variants()->orderBy('id')->first();
        $category = $product->category()->first();
        throw_if($variant === null || $category === null, \RuntimeException::class, __('У товара нет конфигурации или категории.'));
        throw_if($configuration !== null && (int) $configuration->product_id !== (int) $product->id, \RuntimeException::class, __('Конфигурация принадлежит другому товару.'));
        $verdicts = app(AttributeKeeper::class)->settle($this->dictionaryRows($specifications), $product->title, $category);
        [$specifications, , $renamed] = $this->underDictionaryKeys($specifications, [], $verdicts);
        // A fact the dictionary places under a characteristic the product already has is that
        // characteristic: the caller adds only what the product lacks, so it is not written twice.
        $present = $product->attributes()->with('definition')->get()->concat($variant->attributes()->with('definition')->get())
            ->map(fn ($value): ?string => $value->definition?->key)->filter()->flip();
        $specifications = array_filter($specifications, fn (mixed $specification): bool => ! is_array($specification)
            || ! in_array($specification['key'] ?? null, $renamed, true) || ! $present->has($specification['key']));
        $this->refused = [];
        $this->syncAttributes($product, $variant, $category, $specifications, variantScoped: $configuration !== null);
        FileCharacteristicValues::dispatch($product->id)->afterCommit();

        // Only what was written: a characteristic that repeats a column and says otherwise was left out (refused()).
        return array_values(array_filter(array_map(fn (mixed $specification): ?string => is_array($specification) ? ($specification['key'] ?? null) : null, $specifications),
            fn (?string $key): bool => $key !== null && ! isset($this->refused[$key])));
    }

    /** @return array<string, string> what the last write left out because it repeats a column and says otherwise: key => why */
    public function refused(): array
    {
        return $this->refused;
    }

    private function assertReadyForApproval(ProductDraft $draft, bool $acceptUnreconciled = false): void
    {
        throw_unless($draft->status === 'pending_review', \RuntimeException::class, __('Черновик уже обработан.'));
        if ($draft->isManualUpload()) {
            $this->assertManualIntakeReady($draft);
        }
        $category = $draft->category
            ? Category::query()->where('slug', $draft->category)->first()
            : null;
        $minimumWidth = $category?->minimumImageWidth() ?? $this->settings->imageMinimumWidth();
        $minimumHeight = $category?->minimumImageHeight() ?? $this->settings->imageMinimumHeight();
        if ($draft->isManualUpload()) {
            // Operator photographs are a deliberate manual input, not a web gallery.
            $minimumWidth = $minimumHeight = 1;
        }
        $media = $draft->media()->lockForUpdate()->get(['width', 'height', 'verification_status']);
        throw_if(
            $media->isEmpty(),
            MissingDraftMediaException::class,
            __('Черновик не содержит проверенных фотографий и не может быть опубликован.'),
        );
        // The frames of a check that could not run are kept - they are real
        // photographs - but they are marked pending, and this button is the
        // last place that distinction can still be honoured. Publishing them
        // would let a Vision timeout finish as an approval, which is the one
        // thing the strategy forbids outright. The button already selected
        // verification_status and had never once looked at it.
        $unverifiedMedia = $media->first(fn ($media): bool => $media->verification_status === 'pending');
        throw_if(
            $unverifiedMedia !== null,
            UnverifiedDraftMediaException::class,
            __('Фотографии черновика не прошли проверку — она не состоялась технически. Публиковать непроверенные кадры нельзя.'),
        );
        $lowResolutionMedia = $media
            ->first(function ($media) use ($minimumWidth, $minimumHeight): bool {
                return (int) $media->width < $minimumWidth
                    || (int) $media->height < $minimumHeight;
            });
        throw_if(
            $lowResolutionMedia !== null,
            LowResolutionDraftMediaException::class,
            $minimumHeight > 0
                ? __('Черновик содержит фото меньше :width×:heightpx и не может быть опубликован. Сначала замените фотографии.', ['width' => $minimumWidth, 'height' => $minimumHeight])
                : __('Черновик содержит фото шириной меньше :widthpx и не может быть опубликован. Высота не ограничена. Сначала замените фотографии.', ['width' => $minimumWidth]),
        );
        // The card's specifications, sources, and photos must describe one
        // exact configuration (PROJECT_STRATEGY.md, "Единый источник
        // карточки") - a photo source chosen after the operator's request
        // did not pin an exact SKU can genuinely be a different, still-
        // suitable configuration than whatever specifications research
        // originally wrote down, and ProductSpecificationReconciler is what
        // checks the two actually agree. Independent of gallery_status: a
        // 'partial' gallery is already publishable today, so this has to
        // gate on its own persisted fact, not on that column.
        // "Принять как есть" (operator decision 2026-10-19): the operator saw the
        // list of unreconciled fields and accepted them; photo checks above stay.
        throw_if(
            ! $acceptUnreconciled && $draft->reconciliationPending(),
            UnreconciledDraftSpecificationsException::class,
            __('Характеристики черновика не сверены с источником выбранных фотографий — публикация невозможна, пока сверка не завершится.'),
        );
    }

    private function doApprove(
        ProductDraft $draft,
        ?User $reviewer,
        ?string $telegramReviewerId,
        bool $acceptUnreconciled = false,
        array $verdicts = [],
    ): Product {
        $this->heldBack = [];
        $this->refused = [];

        return DB::transaction(function () use ($draft, $reviewer, $telegramReviewerId, $acceptUnreconciled, $verdicts): Product {
            $draft = ProductDraft::query()->lockForUpdate()->with(['telegramUpdate', 'media'])->findOrFail($draft->id);
            $this->assertReadyForApproval($draft, $acceptUnreconciled);
            // The search's text is cleaned once more, which changes nothing in a text cleaned before;
            // a text a person wrote or edited is approved as written (decision of 2026-12-17). Taking
            // sentences out does not undo the check of the card's facts.
            $byPerson = $draft->describedByPerson();
            $normalizedDescription = $this->publicDescription->normalize([
                'title' => $draft->title,
                'model' => $draft->model,
                'color' => $draft->color,
                'description' => $draft->description,
                'research_notes' => $draft->research_notes,
                'specifications' => $draft->specifications,
                'translations' => $draft->translations,
            ], $byPerson);
            $byPerson ? $draft->update($normalizedDescription)
                : ProductDraft::withReconciliationWrite(fn () => ProductDraft::withSearchText(fn () => $draft->update($normalizedDescription)));
            $productType = in_array($draft->product_type, ['laptop', 'desktop', 'component', 'other'], true)
                ? $draft->product_type
                : $this->guessProductType($draft);
            // The same placement the card showed before «Добавить» (decision of 2026-11-25).
            $placement = app(CatalogPlacement::class)->place($productType, $draft->category);
            $category = $placement->category;
            throw_unless(
                $category,
                \RuntimeException::class,
                match (count($placement->candidates)) {
                    0 => __('Категория не определена: в каталоге нет активной категории для типа товара «:type».', ['type' => $productType]),
                    1 => __('Категория не определена: общей категории для типа товара «:type» нет, есть только вид «:kind». Выберите категорию в черновике.',
                        ['type' => $productType, 'kind' => $placement->candidates[0]]),
                    default => __('Категория не определена: для типа товара «:type» подходят несколько разделов (:candidates). Выберите категорию в черновике.',
                        ['type' => $productType, 'candidates' => implode(', ', $placement->candidates)]),
                },
            );

            $brand = $this->resolveBrand($draft->brand);
            $catalogIdentity = app(ProductCatalogIdentity::class);
            $card = $draft->only(['brand', 'model', 'title', 'specifications']);
            $targetId = $draft->isManualUpload() ? data_get($draft->manualIntake(), 'target_product_id') : null;
            if ($targetId) {
                $product = Product::query()->lockForUpdate()->findOrFail($targetId);
                $variantId = data_get($draft->manualIntake(), 'target_variant_id');
                $variant = $variantId ? $product->variants()->lockForUpdate()->findOrFail($variantId) : null;
                throw_unless(hash_equals((string) data_get($draft->manualIntake(), 'catalog_fingerprint'),
                    app(TelegramCatalogEditor::class)->fingerprint($product, $variant)),
                    \RuntimeException::class, __('Товар изменён после открытия редактора. Откройте актуальную карточку заново.'));
                $other = $catalogIdentity->find($card);
                throw_if($other && $other->id !== $product->id, \RuntimeException::class,
                    __('Изменённая идентичность совпадает с другим товаром каталога. Объединение требует отдельного решения.'));
                if ($product->title !== $draft->title || $product->model !== $draft->model
                    || $product->brand?->name !== $draft->brand
                    || ($variant && array_filter($variant->only(['sku', 'mpn', 'gtin'])) !== ProductCatalogIdentity::identifiers($draft->specifications ?? []))) {
                    $product->canonical_key = $catalogIdentity->keyForNewProduct($card);
                }
            } else {
                $product = $catalogIdentity->find($card);
                throw_if($draft->isManualUpload() && $product !== null, \RuntimeException::class,
                    __('Такой товар уже есть в каталоге. Откройте его через /edit вместо повторного добавления.'));
                $product ??= new Product(['canonical_key' => $catalogIdentity->keyForNewProduct($card)]);
            }

            if (! $product->exists) {
                $product->slug = $this->uniqueSlug($draft);
            }

            $product->fill([
                'category_id' => $category->id,
                'brand_id' => $brand?->id,
                'product_type' => $productType,
                'status' => $targetId ? $product->status : 'published',
                'title' => $draft->title,
                // A known product keeps its model code when the card writes it inside a sticker's line.
                'model' => $product->exists && ! $targetId && filled($draft->model)
                    ? ProductCatalogIdentity::keptCode($product->model, $draft->model) : $draft->model,
                'description' => $normalizedDescription['description'],
                'translations' => self::keptTranslations($product->translations, CatalogLocales::textTranslations($draft->translations)),
                'confidence' => max((float) $product->confidence, (float) $draft->confidence),
                'is_active' => $targetId ? $product->is_active : true,
                'published_at' => $product->published_at ?: now(),
            ])->save();

            $variant = $this->upsertVariant($product, $draft);
            [$specifications, $specificationTranslations] = $this->underDictionaryKeys($draft->specifications ?? [],
                CatalogLocales::specificationTranslations($draft->translations), $verdicts);
            $unchangedGlobalKeys = [];
            if ($targetId) {
                $keys = collect($specifications)->map(fn ($spec) => $spec['key'] ?? $this->canonicalAttributeKey($spec['name']))->all();
                $variant->attributes()->whereHas('definition', fn ($definition) => $definition->whereNotIn('key', $keys))->delete();
                $unchangedGlobalKeys = $this->preserveOtherVariantAttributes($product, $variant, $specifications);
            }
            $this->syncAttributes($product, $variant, $category, $specifications,
                $specificationTranslations, (bool) $targetId, $unchangedGlobalKeys);
            $this->syncSources($product, $variant, $draft);

            $draft->update([
                'status' => 'approved',
                'reviewed_at' => now(),
                'reviewed_by_user_id' => $reviewer?->id,
                'reviewed_by_telegram_user_id' => $telegramReviewerId,
                'rejection_reason' => null,
                'approved_product_id' => $product->id,
                'approved_variant_id' => $variant->id,
            ]);

            if ($targetId) {
                $origin = $draft->telegramUpdate()->lockForUpdate()->firstOrFail();
                $payload = $origin->payload ?? [];
                $payload['_manual_product_intake']['approved_catalog_fingerprint'] = app(TelegramCatalogEditor::class)->fingerprint($product->fresh(), $variant->fresh());
                $payload['_manual_product_intake']['approved_draft_media_fingerprint'] = app(TelegramCatalogDraftMedia::class)->galleryFingerprint($draft);
                $origin->update(['payload' => $payload]);
            }

            StoreProductImages::dispatch($product->id, $variant->id, $draft->id)->afterCommit();
            ChooseCardHighlights::dispatch($product->id)->afterCommit();
            // A value the category already holds in another spelling takes that spelling (decision of 2026-12-02).
            FileCharacteristicValues::dispatch($product->id)->afterCommit();
            // What the product has beyond its category's form is put to the operator (decision of 2026-11-13).
            ProposeFormAdditions::dispatch($product->id, (string) ($draft->telegramUpdate?->chat_id ?: $draft->telegram_review_chat_id) ?: null, $this->heldBack)->afterCommit();
            // What the card lacks in a shop language is translated from its English text. A
            // correction in the operator's words drops what it changed; a card whose check of
            // facts never ran comes with no translation at all, and such cards used to be
            // published untranslated with nothing asking for them again.
            if (app(CatalogTextTranslator::class)->lacksTranslations($product->fresh())) {
                TranslateProductText::dispatch($product->id)->afterCommit();
            }

            return $product;
        });
    }

    /**
     * The card's translations over the ones the product or configuration already has. The same
     * product comes in again, and a card whose check of facts never ran comes with no translation:
     * replacing wiped the sleeping card's paid translations, and its page stood in English until
     * they were made again. A kept translation of a text the card changes is dropped on save
     * (InvalidatesStaleTextTranslations), so only translations of the current text stay.
     *
     * @param  array<string, mixed>|null  $current
     * @param  array<string, array<string, string>>|null  $card
     * @return array<string, mixed>|null
     */
    private static function keptTranslations(?array $current, ?array $card): ?array
    {
        $kept = is_array($current) ? $current : [];
        foreach ($card ?? [] as $locale => $fields) {
            $kept[$locale] = [...(is_array($kept[$locale] ?? null) ? $kept[$locale] : []), ...$fields];
        }

        return $kept === [] ? $card : $kept;
    }

    public function reject(
        ProductDraft $draft,
        ?User $reviewer = null,
        ?string $telegramReviewerId = null,
        ?string $reason = null,
    ): void {
        DB::transaction(function () use ($draft, $reviewer, $telegramReviewerId, $reason): void {
            $draft = ProductDraft::query()->lockForUpdate()->findOrFail($draft->id);
            throw_unless($draft->status === 'pending_review', \RuntimeException::class, __('Черновик уже обработан.'));
            $draft->update([
                'status' => 'rejected',
                'reviewed_at' => now(),
                'reviewed_by_user_id' => $reviewer?->id,
                'reviewed_by_telegram_user_id' => $telegramReviewerId,
                'rejection_reason' => $reason,
            ]);
        });
    }

    /** The brand the card names: one the catalog spells so, its other spellings included (decision of 2026-12-19). */
    private function resolveBrand(?string $name): ?Brand
    {
        return Brand::named($name);
    }

    private function uniqueSlug(ProductDraft $draft): string
    {
        $base = Str::slug($draft->title) ?: "product-{$draft->id}";

        return Product::query()->where('slug', $base)->exists() ? "{$base}-{$draft->id}" : $base;
    }

    private function upsertVariant(Product $product, ProductDraft $draft): ProductVariant
    {
        $identifiers = collect(ProductCatalogIdentity::identifiers($draft->specifications ?? []));
        // Specification text is written by an AI, so one day the same machine
        // arrives as "32 GB" and the next as "32 ГБ" - hashed raw, those became
        // one product with two variants. Transliteration folds the alphabets
        // together and collapsing punctuation folds "32gb" in with them. It
        // deliberately stops there: turning "1 TB" into "1024 GB" would be a
        // guess about the world, not a normalization of how it was written.
        $normalize = fn (string $text): string => trim((string) preg_replace(
            '/[^a-z0-9]+/',
            '',
            Str::lower(Str::ascii($text)),
        ));
        $specifications = collect($draft->specifications ?? [])
            ->mapWithKeys(fn (mixed $item, mixed $key): array => [
                $normalize((string) (is_array($item) ? ($item['name'] ?? $key) : $key)) => $normalize((string) (is_array($item) ? ($item['value'] ?? '') : $item)),
            ])->sortKeys()->all();
        $fingerprint = sha1(json_encode([
            'color' => Str::lower((string) $draft->color),
            'sku' => $identifiers->get('sku'),
            'mpn' => $identifiers->get('mpn'),
            'gtin' => $identifiers->get('gtin') ?: $identifiers->get('ean') ?: $identifiers->get('upc'),
            'specifications' => $specifications,
            ...(($draft->condition ?? 'new') !== 'new' ? ['condition' => $draft->condition] : []),
        ], JSON_UNESCAPED_UNICODE));
        $targetVariantId = $draft->isManualUpload() ? data_get($draft->manualIntake(), 'target_variant_id') : null;
        $variant = $targetVariantId ? $product->variants()->findOrFail($targetVariantId) : (($identifiers->isNotEmpty()
            ? app(ProductCatalogIdentity::class)->variant($product, $draft->specifications ?? [], $draft->condition ?? 'new', model: $draft->model)
            : null) ?? ProductVariant::query()->firstOrNew([
                'product_id' => $product->id,
                'fingerprint' => $fingerprint,
            ]));
        // A card merged into a known variant may name it by another code; the
        // code it does not mention stays. An operator's edit replaces them all.
        $keepCodes = $variant->exists && ! $targetVariantId;

        $commercial = $draft->manualIntake()['commercial'] ?? [];
        $quantityChanged = isset($commercial['quantity'])
            && (! $targetVariantId || (int) $commercial['quantity'] !== (int) $variant->quantity);
        // A card is made because the item is there (operator's decision, 2026-11-11): approved with no quantity stated and nothing in stock, it is one item in stock.
        // An edit of an existing card through the Telegram editor says what it means and is left alone.
        $firstItem = ! isset($commercial['quantity']) && ! $targetVariantId && (int) $variant->quantity === 0;

        $variant->fill([
            'name' => $targetVariantId ? $variant->name : ($draft->color ?: ProductVariant::DEFAULT_NAME),
            // A card joined to a known item may write its code as the line a sticker prints around
            // it (a lot or serial with the part number): the stored code stays (decision of 2026-11-22).
            'sku' => $keepCodes ? ProductCatalogIdentity::keptCode($variant->sku, $identifiers->get('sku')) : $identifiers->get('sku'),
            'mpn' => $keepCodes ? ProductCatalogIdentity::keptCode($variant->mpn, $identifiers->get('mpn')) : $identifiers->get('mpn'),
            'gtin' => ($identifiers->get('gtin') ?: $identifiers->get('ean') ?: $identifiers->get('upc')) ?: ($keepCodes ? $variant->gtin : null),
            'color' => $draft->color,
            'condition' => $draft->condition ?? 'new',
            'translations' => self::keptTranslations($variant->translations, CatalogLocales::textTranslations($draft->translations)),
            'currency' => $commercial['currency'] ?? ($variant->currency ?: 'CZK'),
            'stock_status' => match (true) {
                $firstItem => 'in_stock',
                $quantityChanged => (int) $commercial['quantity'] > 0 ? 'in_stock' : 'out_of_stock',
                default => $variant->stock_status ?: 'unknown',
            },
            'is_default' => $variant->exists ? $variant->is_default : ! $product->variants()->exists(),
            'is_active' => $targetVariantId ? $variant->is_active : true,
            ...(array_key_exists('price_amount', $commercial) ? ['price' => $commercial['price_amount']] : []),
            ...(isset($commercial['quantity']) ? ['quantity' => $commercial['quantity']] : ($firstItem ? ['quantity' => 1] : [])),
            ...(array_key_exists('warranty_months', $commercial) ? ['warranty_months' => $commercial['warranty_months']] : []),
        ]);
        // One EAN is one item in one condition, and one product holds it (decision of 2026-12-13: its own
        // configurations may share it). A card whose other codes say it is not the item already holding
        // its EAN stops here with both named, instead of the code rule refusing the row without the codes
        // (#454 on the second installation, decision of 2026-11-22).
        if (filled($variant->gtin)) {
            $holder = ProductVariant::holderOf('gtin', $variant->gtin, $variant->condition, $variant->product_id, $variant->getKey());
            throw_if($holder !== null, \RuntimeException::class, 'Товар не добавлен: EAN '.$variant->gtin.' уже у товара #'.$holder?->product_id
                .' «'.$holder?->product?->title.'»'.(filled($holder?->mpn) ? ', артикул '.$holder?->mpn : '')
                .'. Коды этой карточки с ним не сходятся, а один EAN — это один товар. Проверьте EAN и артикул в карточке или откройте товар #'
                .$holder?->product_id.'.');
        }
        $variant->save();

        return $variant;
    }

    private function assertManualIntakeReady(ProductDraft $draft): void
    {
        foreach (['draft-upload', 'draft-fields', 'draft-enrich', 'draft-photo-actions'] as $operation) {
            throw_if(Cache::has("{$operation}:{$draft->id}:queued"), \RuntimeException::class,
                __('Карточка ещё обрабатывается. Дождитесь актуального результата перед сохранением.'));
        }
        throw_unless(($draft->manualIntake()['status'] ?? '') === 'ready'
            && filled($draft->title) && in_array($draft->condition, ProductCondition::VALUES, true)
            && Category::query()->where('slug', $draft->category)->where('is_active', true)->exists(),
            \RuntimeException::class, __('В ручной карточке не хватает обязательных данных или есть противоречия. Сначала исправьте её.'));
        foreach ($draft->media()->get() as $media) {
            $valid = filled($media->disk) && filled($media->path)
                && in_array($media->verification_status, ['manual', 'verified', 'source_verified'], true)
                && Storage::disk($media->disk)->exists($media->path);
            $size = $valid ? @getimagesize(Storage::disk($media->disk)->path($media->path)) : false;
            throw_unless($size !== false && $size[0] > 0 && $size[1] > 0,
                UnverifiedDraftMediaException::class, __('Файл ручной фотографии недоступен или повреждён. Загрузите его заново.'));
        }
    }

    /**
     * Removing/changing an inherited value affects only the reviewed variant.
     * Keep untouched globals shared; materialize affected values for siblings first.
     *
     * @return array<int, string> Keys whose global values must remain untouched.
     */
    private function preserveOtherVariantAttributes(Product $product, ProductVariant $variant, array $specifications): array
    {
        $wanted = collect($specifications)->keyBy(fn ($spec): string => $spec['key'] ?? $this->canonicalAttributeKey($spec['name']));
        $kept = [];
        $selectedDefinitions = $variant->attributes()->pluck('attribute_definition_id')->all();
        foreach ($product->attributes()->whereNull('product_variant_id')->with('definition')->get() as $global) {
            $key = $global->definition->key;
            $spec = $wanted->get($key);
            if ($spec && in_array($global->attribute_definition_id, $selectedDefinitions, true)) {
                // An existing override already separates this variant from the shared value.
                continue;
            }
            if ($spec && trim((string) $spec['value']) === trim((string) $global->value)
                && trim((string) ($spec['unit'] ?? $global->unit)) === trim((string) $global->unit)
                && ! in_array($global->attribute_definition_id, $selectedDefinitions, true)) {
                $kept[] = $key;

                continue;
            }
            foreach ($product->variants()->whereKeyNot($variant->id)->get() as $sibling) {
                // A colour that would say otherwise than the sibling's own column stays off it (decision of 2026-12-19).
                if (RepeatedColumns::refusal($key, (string) $global->value, null, (int) $sibling->id) !== null) {
                    continue;
                }
                $sibling->attributes()->firstOrCreate(['attribute_definition_id' => $global->attribute_definition_id], [
                    ...$global->only(['value', 'normalized_value', 'numeric_value', 'boolean_value', 'unit', 'translations']),
                    'product_id' => null,
                ]);
            }
            $global->delete();
        }

        return $kept;
    }

    /**
     * @param  array<string, array<string, array{name: string, value: string}>>  $translations  locale => key => translated name/value
     */
    private function syncAttributes(Product $product, ProductVariant $variant, Category $category, array $specifications, array $translations = [], bool $variantScoped = false, array $unchangedGlobalKeys = []): void
    {
        $standard = app(CategoryStandard::class);
        $form = $standard->form($category);
        $examples = $form->mapWithKeys(fn (AttributeDefinition $definition): array => [$definition->id => $definition->pivot->example])->all();
        $formOnly = $form->isNotEmpty() && (bool) ($category->standardSource('form')?->form_only ?? false);
        foreach ($specifications as $key => $specification) {
            $label = is_array($specification)
                ? ($specification['name'] ?? $specification['label'] ?? (is_string($key) ? $key : 'Характеристика'))
                : (is_string($key) ? $key : 'Характеристика');
            $rawValue = is_array($specification) ? ($specification['value'] ?? null) : $specification;
            $rawValue = is_scalar($rawValue) ? TextValue::trimmed((string) $rawValue) : null;
            if (blank($rawValue)) {
                continue;
            }

            $suppliedKey = is_array($specification) ? ($specification['key'] ?? null) : null;
            $attributeKey = is_string($suppliedKey) && preg_match('/^[a-z0-9_-]+$/', $suppliedKey) === 1
                ? $suppliedKey
                : $this->canonicalAttributeKey((string) $label);
            if (in_array($attributeKey, $unchangedGlobalKeys, true)) {
                continue;
            }
            // The condition is a column of each offer, never a characteristic (decision of 2026-12-19): not even its name is made.
            if ($attributeKey === RepeatedColumns::CONDITION) {
                $this->refused[$attributeKey] = (string) RepeatedColumns::refusal($attributeKey, (string) $rawValue, $product->id, null);

                continue;
            }
            [$dataType, $unit] = $this->typeOf($attributeKey, (string) $rawValue);
            $isVariantAttribute = in_array($attributeKey, self::FILTERABLE_ATTRIBUTE_KEYS, true);
            $definition = AttributeDefinition::query()->firstOrCreate(
                ['key' => $attributeKey],
                [
                    'label' => $this->canonicalLabel($attributeKey, (string) $label),
                    'data_type' => $dataType,
                    'default_unit' => $unit,
                    'is_filterable' => AttributeDefinition::filterableByDefault($attributeKey),
                    'is_variant' => $isVariantAttribute,
                ],
            );
            // The definition decides how a value is stored: a number by its type and unit
            // (an HDD's 5400 rpm, a module's 16 GB), the configuration or the product by its
            // scope. The seven laptop keys above only shape a definition created on the spot.
            $isVariantAttribute = (bool) $definition->is_variant;
            // The category's standard writes the value (decision of 2026-11-13): the variant its example
            // names, a number with the characteristic's own unit («16гб» is «16 GB»).
            $rawValue = $standard->standardValue($definition, (string) $rawValue, $examples[$definition->id] ?? null);
            // A number keeps the characteristic's unit beside it; the value itself reads its cell and number (AttributeValue::read).
            $unit = $definition->data_type === 'number' && Measure::read((string) $rawValue, null, $definition->default_unit) !== null
                ? $definition->default_unit : null;
            // A characteristic without a group gets the one proposed for it, new or not (decision
            // of 2026-11-13); a group someone set stays.
            if ($definition->attribute_group_id === null && is_array($specification)) {
                $group = AiAttributeGroups::resolve($specification['group'] ?? null);
                if ($group !== null) {
                    $definition->update(['attribute_group_id' => $group->id]);
                }
            }
            if (is_array($specification) && ($specification['_remember'] ?? []) !== []) {
                app(AttributeDictionary::class)->remember($definition, ...array_map('strval', $specification['_remember']));
            }
            // «Only the form's fields» (decision of 2026-11-13): the rest waits for the operator's word.
            if ($formOnly && ! isset($examples[$definition->id]) && ! in_array($definition->key, AttributeDefinition::IDENTIFIER_KEYS, true)) {
                $this->heldBack[] = ['definition_id' => $definition->id, 'value' => (string) $rawValue, 'unit' => $unit,
                    'variant_id' => $variantScoped || $isVariantAttribute ? $variant->id : null];

                continue;
            }
            $definition->categories()->syncWithoutDetaching([$category->id]);
            // A definition is shared by every product, and its label may have
            // been edited by hand: only names it does not have yet are added.
            // The card's own name is the English one.
            $missingNames = array_diff_key([
                CatalogLocales::CONTENT_SOURCE => trim((string) $label),
                ...array_filter(array_map(fn (array $items): ?string => $items[$attributeKey]['name'] ?? null, $translations)),
            ], $definition->translations ?? []);
            if ($missingNames !== []) {
                $definition->update(['translations' => [...($definition->translations ?? []), ...$missingNames]]);
            }
            $valueTranslations = array_filter(array_map(fn (array $items): ?string => $items[$attributeKey]['value'] ?? null, $translations));
            $belongsToVariant = $variantScoped || $isVariantAttribute;
            // A colour or a brand that says otherwise than the card's own column is left out; the column stays the card's word.
            $refusal = RepeatedColumns::refusal($definition->key, trim((string) $rawValue), $belongsToVariant ? null : $product->id,
                $belongsToVariant ? $variant->id : null);
            if ($refusal !== null) {
                $this->refused[$definition->key] = $refusal;

                continue;
            }
            $current = ($belongsToVariant ? $variant->attributes() : $product->attributes())
                ->where('attribute_definition_id', $definition->id)->first();
            $suppliedUnit = is_array($specification) && array_key_exists('unit', $specification)
                ? $specification['unit'] : ($current?->unit ?? $definition->default_unit ?? $unit);
            if ($current !== null && AttributeValue::sameText(trim((string) $rawValue), trim((string) ($variantScoped ? $suppliedUnit : $unit)),
                trim((string) $current->value), trim((string) $current->unit))) {
                // The same value again, as when the same product comes in again: its translations
                // stay where the card brings none, the card's own win.
                $valueTranslations = [...array_filter((array) ($current->translations ?? []),
                    fn (mixed $text): bool => is_string($text) && trim($text) !== ''), ...$valueTranslations];
            }
            $owner = $belongsToVariant ? $variant->attributes() : $product->attributes();
            $typedFields = ['unit' => $unit];
            if ($variantScoped) {
                if ($current !== null && trim((string) $current->value) === trim((string) $rawValue)
                    && trim((string) $current->unit) === trim((string) $suppliedUnit)
                    && ($current->translations ?? []) == $valueTranslations) {
                    continue;
                }
                $normalized = app(ManualProductAttributes::class)->normalize([
                    'attribute_definition_id' => $definition->id, 'value' => $rawValue, 'unit' => $suppliedUnit,
                ]);
                $typedFields = array_intersect_key($normalized ?? [], array_flip(['normalized_value', 'numeric_value', 'boolean_value', 'unit']));
            }
            $owner->updateOrCreate(
                ['attribute_definition_id' => $definition->id],
                [
                    'product_id' => $belongsToVariant ? null : $product->id,
                    'product_variant_id' => $belongsToVariant ? $variant->id : null,
                    'value' => trim((string) $rawValue),
                    ...$typedFields,
                    // Replaced, not merged, when the value is new: a translation of an
                    // older value must not survive next to a new English value.
                    'translations' => $valueTranslations === [] ? null : $valueTranslations,
                ],
            );
        }
    }

    private function syncSources(Product $product, ProductVariant $variant, ProductDraft $draft): void
    {
        $sources = collect($draft->sources ?? [])->concat(
            collect($draft->specifications ?? [])
                ->filter(fn ($spec) => is_array($spec) && filled($spec['source_url'] ?? null))
                ->map(fn ($spec) => ['url' => $spec['source_url'], 'type' => 'web']),
        )->unique('url');

        foreach ($sources as $source) {
            $url = $source['url'] ?? null;

            if (! is_string($url) || $url === '') {
                continue;
            }

            $product->sources()->firstOrCreate(
                ['url' => $url, 'product_variant_id' => $variant->id],
                [
                    'product_draft_id' => $draft->id,
                    'title' => $source['title'] ?? (parse_url($url, PHP_URL_HOST) ?: 'Источник'),
                    'domain' => parse_url($url, PHP_URL_HOST),
                    'source_type' => in_array(($source['type'] ?? null), ProductSourceTypes::VALUES, true) ? $source['type'] : 'web',
                    'retrieved_at' => now(),
                    'confidence' => $draft->confidence,
                ],
            );
        }
    }

    private function guessProductType(ProductDraft $draft): string
    {
        $haystack = Str::lower($draft->title.' '.$draft->model.' '.json_encode($draft->specifications));
        // Component keywords (cpu, ram, ssd…) appear in laptop/desktop specs too,
        // so they are matched against the identity only, not the specifications.
        $identity = Str::lower($draft->title.' '.$draft->model);

        return match (true) {
            Str::contains($haystack, [
                'laptop', 'notebook', 'ноутбук', 'macbook', 'legion', 'ideapad', 'thinkpad',
                'vivobook', 'zenbook', 'pavilion', 'aspire', 'inspiron', 'surface laptop',
            ]) => 'laptop',
            Str::contains($haystack, ['desktop', 'workstation', 'компьютер', 'готовый пк', 'mini pc']) => 'desktop',
            Str::contains($identity, [
                'gpu', 'cpu', 'видеокарт', 'процессор', 'motherboard', 'материн', 'ram', 'оператив',
                'ssd', 'hdd', 'накопител', 'power supply', 'блок питания', 'cooler', 'кулер',
                'корпус', 'case', 'monitor', 'монитор', 'keyboard', 'клавиатур', 'mouse', 'мыш',
            ]) => 'component',
            default => 'other',
        };
    }

    private function canonicalAttributeKey(string $label): string
    {
        // A name the dictionary knows is its key; the word table below is for names it does not.
        if (($known = app(AttributeDictionary::class)->find(null, $label)) !== null) {
            return $known->key;
        }
        $label = Str::lower($label);

        return match (true) {
            Str::contains($label, ['cpu', 'processor', 'процессор']) => 'cpu',
            Str::contains($label, ['gpu', 'graphics', 'video', 'видео']) => 'gpu',
            Str::contains($label, ['ram', 'memory', 'оператив']) => 'ram',
            Str::contains($label, ['storage', 'ssd', 'накопител']) => 'storage',
            Str::contains($label, ['refresh', 'частот']) => 'refresh_rate',
            Str::contains($label, ['screen size', 'diagonal', 'диагонал']) => 'screen_size',
            Str::contains($label, ['display', 'screen', 'экран']) => 'display',
            in_array($label, self::FILTERABLE_ATTRIBUTE_KEYS, true) => $label,
            default => Str::slug($label, '_') ?: 'attribute_'.substr(sha1($label), 0, 12),
        };
    }

    private function canonicalLabel(string $key, string $fallback): string
    {
        return match ($key) {
            'cpu' => 'Процессор',
            'gpu' => 'Видеокарта',
            'ram' => 'Оперативная память',
            'storage' => 'Накопитель',
            'display' => 'Дисплей',
            'screen_size' => 'Диагональ',
            'refresh_rate' => 'Частота экрана',
            default => trim($fallback),
        };
    }

    /**
     * The type and unit a new characteristic is created with. One of the starter list has the list's, whatever its first
     * value is written like (decision of 2026-12-27): «3200 MHz» makes `data_rate` a number in MT/s, as every shop has it.
     * Any other is a number when its first value is a bare number with a unit the shop knows, in that unit: «450 W» makes
     * a number in W. A note, a range, a list or a
     * number without a unit says too little of what the next card will bring: text.
     *
     * @return array{0: string, 1: ?string}
     */
    private function typeOf(string $key, string $value): array
    {
        if (($starter = StarterCatalogSeeder::attributeType($key)) !== null) {
            return $starter;
        }
        $unit = Measure::unitOf($value);

        return $unit !== null ? ['number', $unit] : ['text', null];
    }
}
