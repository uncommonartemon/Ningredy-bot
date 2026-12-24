<?php

namespace App\Jobs;

use App\Models\AppSetting;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\ProductVariant;
use App\Services\Ai\AiUsageReporter;
use App\Services\Products\CardTranslationState;
use App\Services\Products\ProductImageStorage;
use App\Services\Products\ProductPhotoManager;
use App\Services\Support\WorkerMemory;
use App\Services\Telegram\DraftTelegramMessageLifecycle;
use App\Services\Telegram\ProductCardPresenter;
use App\Services\Telegram\TelegramCatalogDraftMedia;
use App\Services\Telegram\TelegramClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Throwable;

class StoreProductImages implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 900;

    public array $backoff = [30, 180];

    public function __construct(
        public int $productId,
        public int $variantId,
        public int $draftId,
        /** @var array<int, int> */
        public array $replaceMediaIds = [],
    ) {
        $this->onQueue('media');
    }

    public function handle(
        ProductImageStorage $storage,
        TelegramClient $telegram,
        DraftTelegramMessageLifecycle $messageLifecycle,
    ): void {
        // Decoding several full-size candidate images into GD bitmaps in the
        // same pass needs more than the default CLI limit. Every queued job gets
        // the workers' image limit (AppServiceProvider); this one asks for it
        // too, for a run outside the queue.
        WorkerMemory::raise((string) config('product-images.worker_memory_limit', '1024M'));

        // A duplicate dispatch (double photos:refind callback tap or a queue
        // retry) would rerun the whole AI image pipeline for the same
        // product; hold a lock instead and retry once the current run ends.
        $lock = Cache::lock("store-product-images:{$this->productId}", 600);

        if (! $lock->get()) {
            $this->release(60);

            return;
        }

        try {
            $this->process($storage, $telegram, $messageLifecycle);
        } finally {
            $lock->release();
        }
    }

    private function process(
        ProductImageStorage $storage,
        TelegramClient $telegram,
        DraftTelegramMessageLifecycle $messageLifecycle,
    ): void {
        $product = Product::query()->find($this->productId);
        $variant = ProductVariant::query()->find($this->variantId);
        $draft = ProductDraft::query()->with('telegramUpdate')->find($this->draftId);

        if (! $product || ! $variant || ! $draft) {
            return;
        }

        $searchStartedAt = now();

        if ($this->replaceMediaIds === [] && $draft->isManualUpload() && data_get($draft->manualIntake(), 'target_product_id')) {
            $stored = app(TelegramCatalogDraftMedia::class)->commit($product, $variant, $draft);
        } elseif ($this->replaceMediaIds === [] && $draft->images_staged_at) {
            $stored = $storage->adoptStaged($product, $variant, $draft);
        } else {
            $stored = $storage->store($product, $variant, $draft, $this->replaceMediaIds);
        }

        if ($this->replaceMediaIds !== []) {
            app(ProductPhotoManager::class)->completeRefind($product, $this->replaceMediaIds, $stored, $variant->id);
            $product->unsetRelation('media');
        }

        $chatId = $draft->telegramUpdate?->chat_id;
        $usageFootnote = $draft->telegram_update_id
            ? $this->usageFootnote($draft->telegram_update_id, $searchStartedAt)
            : '';

        if ($chatId) {
            $postUpdated = false;
            $reviewTarget = $messageLifecycle->reviewTarget($draft);

            if ($reviewTarget !== null) {
                try {
                    $postUpdated = $this->updateDraftPost(
                        $telegram,
                        $reviewTarget,
                        $draft,
                        $product,
                        $variant,
                        $usageFootnote,
                    );
                } catch (Throwable $exception) {
                    report($exception);
                }
            }

            if ($postUpdated) {
                $messageLifecycle->finalizeEditedReview($telegram, $draft);

                return;
            }

            try {
                if ($this->sendProductPost($telegram, $chatId, $product, $variant, $usageFootnote, $draft)) {
                    $messageLifecycle->finalizeFallbackPost($telegram, $draft);

                    return;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        if ($chatId) {
            $media = $stored > 0
                ? $product->media()
                    ->whereIn('verification_status', ['verified', 'source_verified', 'manual'])
                    ->orderByDesc('is_primary')
                    ->orderBy('sort_order')
                    ->first()
                : null;

            if ($media?->disk && $media?->path) {
                try {
                    $telegram->sendPhotoFile(
                        $chatId,
                        Storage::disk($media->disk)->path($media->path),
                        $product->title.($draft->isManualUpload() ? ' — фото пользователя' : ' - Vision verified'),
                    );
                } catch (Throwable $exception) {
                    report($exception);
                }
            }

            $message = $draft->isManualUpload()
                ? 'Ручная карточка сохранена. Фото в каталоге: '.$product->media()->where('product_variant_id', $variant->id)->count().'.'
                : ($stored > 0
                ? "Фото проверены Vision и сохранены: {$stored}."
                : 'Подходящие фото товара не найдены. Товар сохранён без изображения; напишите "найди фото заново" или добавьте вручную в Filament.');
            $this->notify($telegram, $chatId, $message.$usageFootnote);
        }
    }

    private function usageFootnote(int $telegramUpdateId, \DateTimeInterface $since): string
    {
        $usage = app(AiUsageReporter::class)->forTelegramUpdate($telegramUpdateId, $since);
        $tokens = (int) ($usage['tokens']['total'] ?? 0);

        if ($tokens <= 0) {
            return '';
        }

        $line = "\n\n🔢 Токены на поиск фото: ".number_format($tokens, 0, '.', ' ');

        if ($usage['estimated_cost_usd'] !== null) {
            $line .= sprintf(' (~$%s)', number_format((float) $usage['estimated_cost_usd'], 4));
        }

        if (($usage['usage_unknown_failures'] ?? 0) > 0) {
            $line .= sprintf(
                ' · %d попытка(и) без usage: итоговая стоимость может быть выше',
                $usage['usage_unknown_failures'],
            );
        }

        return $line;
    }

    public function failed(?Throwable $exception): void
    {
        $draft = ProductDraft::query()->with('telegramUpdate')->find($this->draftId);
        $chatId = $draft?->telegramUpdate?->chat_id;

        if ($chatId) {
            $this->notify(
                app(TelegramClient::class),
                $chatId,
                'Не удалось обработать фотографии после повторной попытки. Товар сохранён; напишите "найди фото заново" или добавьте вручную в Filament.',
            );
        }
    }

    private function notify(TelegramClient $telegram, string $chatId, string $message): void
    {
        try {
            $telegram->sendMessage($chatId, $message);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function sendProductPost(TelegramClient $telegram, string $chatId, Product $product, ProductVariant $variant, string $usageFootnote = '', ?ProductDraft $draft = null): bool
    {
        $media = $product->media()
            ->where('type', 'image')
            ->when($draft && data_get($draft->manualIntake(), 'target_variant_id'),
                fn ($query) => $query->where('product_variant_id', data_get($draft->manualIntake(), 'target_variant_id')))
            ->whereIn('verification_status', ['verified', 'source_verified', 'manual'])
            ->orderByDesc('is_primary')
            ->orderBy('sort_order')
            ->get()
            ->filter(fn ($item): bool => filled($item->disk) && filled($item->path))
            ->filter(fn ($item): bool => is_file(Storage::disk($item->disk)->path($item->path))
                && is_readable(Storage::disk($item->disk)->path($item->path)))
            ->take(10)
            ->values();

        if ($media->isEmpty()) {
            return false;
        }

        $paths = $media->map(fn ($item): string => Storage::disk($item->disk)->path($item->path))->all();
        $caption = $this->caption($product, $variant, $media->pluck('source_url')->filter()->all(), $draft).$usageFootnote;
        $telegram->sendMediaGroupFiles($chatId, $paths, $caption);

        return true;
    }

    /**
     * Keep the existing draft album in chat and turn its caption into the
     * final catalog confirmation instead of sending the same photos again.
     *
     * @param  array{chat_id: string, message_id: int, has_media: bool}  $reviewTarget
     */
    private function updateDraftPost(
        TelegramClient $telegram,
        array $reviewTarget,
        ProductDraft $draft,
        Product $product,
        ProductVariant $variant,
        string $usageFootnote = '',
    ): bool {
        $caption = app(DraftTelegramMessageLifecycle::class)
            ->finalizedReviewCaption($draft, $this->result($product, $variant, $draft, $product->notShownReason()));

        // Drafts created before telegram_review_caption was introduced still
        // need the old final-post fallback.
        if ($caption === null) {
            $sourceUrls = $product->media()
                ->where('type', 'image')
                ->when(data_get($draft->manualIntake(), 'target_variant_id'),
                    fn ($query) => $query->where('product_variant_id', data_get($draft->manualIntake(), 'target_variant_id')))
                ->whereIn('verification_status', ['verified', 'source_verified', 'manual'])
                ->orderByDesc('is_primary')
                ->orderBy('sort_order')
                ->pluck('source_url')
                ->filter()
                ->all();
            $caption = $this->caption($product, $variant, $sourceUrls, $draft).$usageFootnote;
        }

        if ($reviewTarget['has_media']) {
            $telegram->editMessageCaption(
                $reviewTarget['chat_id'],
                $reviewTarget['message_id'],
                $caption,
            );
        } else {
            $telegram->editMessageText(
                $reviewTarget['chat_id'],
                $reviewTarget['message_id'],
                $caption,
            );
        }

        return true;
    }

    /** @param array<int, string> $photoSourceUrls */
    private function caption(Product $product, ProductVariant $variant, array $photoSourceUrls = [], ?ProductDraft $draft = null): string
    {
        $product->loadMissing('brand');
        $identity = collect([$product->brand?->name, $product->model])->filter()->unique()->implode(' · ');
        $reason = $product->notShownReason();
        $result = $this->result($product, $variant, $draft, $reason);
        $header = "{$result}\n\n{$product->title}";

        if ($identity !== '') {
            $header .= "\n{$identity}";
        }

        $publicUrl = rtrim((string) AppSetting::valueFor(
            AppSetting::TELEGRAM_PROXY_URL,
            (string) config('services.telegram.proxy_url'),
        ), '/');
        // A product the site does not show has no page to link (decision of 2026-12-19): the post says why instead,
        // unless its first line already did.
        $footer = match (true) {
            $reason === null => $publicUrl !== '' ? "\n\n{$publicUrl}/products/{$product->slug}" : '',
            $result === ProductCardPresenter::savedNotShown($product, $reason) => '',
            default => "\n\n".ProductCardPresenter::notShownLine($product, $reason),
        };
        // Still waiting for its translation when the photos are in: said once, in the card that stays.
        $translation = app(CardTranslationState::class)->pendingNote($product);
        $footer .= $translation !== null ? "\n{$translation}" : '';
        $sourcesLine = $this->photoSourcesLine($photoSourceUrls);
        $footer .= $sourcesLine !== '' ? "\n\n{$sourcesLine}" : '';
        $description = trim((string) $product->description);
        $available = max(0, 1024 - mb_strlen($header.$footer) - 4);

        return $header.($description !== '' ? "\n\n".mb_substr($description, 0, $available) : '').$footer;
    }

    /**
     * The post's first line: what happened to the product. A card confirmed without a price is saved and appears on the
     * site once it has a price (decision of 2026-12-19), so it is not «добавлен в каталог» like one the site shows; one
     * whose configuration with a price is switched off appears once that is switched on; a configuration without a price
     * added to a product the site shows is saved and offered once it has a price.
     */
    private function result(Product $product, ProductVariant $variant, ?ProductDraft $draft, ?string $reason): string
    {
        return match (true) {
            $draft !== null && (bool) data_get($draft->manualIntake(), 'target_product_id') => "✅ Товар #{$product->id} обновлён",
            default => ProductCardPresenter::savedNotShown($product, $reason, $variant) ?? "✅ Товар #{$product->id} добавлен в каталог",
        };
    }

    /** @param array<int, string> $sourceUrls */
    private function photoSourcesLine(array $sourceUrls): string
    {
        $hosts = collect($sourceUrls)
            ->map(fn (string $url): string => (string) parse_url($url, PHP_URL_HOST))
            ->filter()
            ->unique()
            ->values();

        return $hosts->isEmpty() ? '' : '📷 Фото с: '.$hosts->implode(', ');
    }
}
