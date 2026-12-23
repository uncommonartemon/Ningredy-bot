<?php

namespace Tests\Feature;

use App\Jobs\ContinueDraftGallerySearch;
use App\Jobs\ProcessDraftPhotoActions;
use App\Jobs\ProcessTelegramMessage;
use App\Jobs\StoreProductImages;
use App\Jobs\TrainDraftGalleryRecipe;
use App\Models\AiRun;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\TelegramUpdate;
use App\Services\Telegram\DraftTelegramInteractionState;
use App\Services\Telegram\DraftTelegramMessageLifecycle;
use App\Services\Telegram\DraftTelegramPresenter;
use App\Services\Telegram\TelegramClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\TestCase;

class TelegramInteractivePanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Cache::flush();
        config([
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.webhook_secret' => 'test-secret',
            'services.telegram.allowed_user_ids' => ['12345'],
        ]);

        Http::fake([
            'https://example.com/product.jpg' => Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg']),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
    }

    public function test_status_and_catalog_commands_are_free_and_do_not_start_the_agent(): void
    {
        Queue::fake();
        foreach (['/status', '🖥 Статус', '/catalog', '📦 Каталог'] as $index => $text) {
            $this->postJson('/api/telegram/webhook', [
                'update_id' => 903001 + $index,
                'message' => ['message_id' => 70 + $index, 'from' => ['id' => 12345],
                    'chat' => ['id' => 98765], 'text' => $text],
            ], $this->headers())->assertOk();
            $this->assertDatabaseHas('telegram_updates', ['update_id' => 903001 + $index, 'status' => 'command']);
        }
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('ai_runs', 0);
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'Состояние проекта'));
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'нет опубликованных товаров'));
    }

    public function test_start_command_shows_the_main_keyboard_without_starting_ai(): void
    {
        Queue::fake();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3001,
            'message' => [
                'message_id' => 70,
                'from' => ['id' => 12345, 'username' => 'admin'],
                'chat' => ['id' => 98765],
                'text' => '/start',
            ],
        ], $this->headers())->assertOk();

        Queue::assertNotPushed(ProcessTelegramMessage::class);
        $this->assertDatabaseHas('telegram_updates', [
            'update_id' => 3001,
            'status' => 'command',
        ]);
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && $request['reply_markup']['keyboard'][0][0]['text'] === '🔎 Найти товар'
        );
    }

    public function test_admin_can_approve_a_draft_with_an_inline_button(): void
    {
        Queue::fake();
        $sourceUpdate = TelegramUpdate::query()->create([
            'update_id' => 3002,
            'telegram_user_id' => '12345',
            'chat_id' => '98765',
            'message_id' => 71,
            'text' => 'Find a laptop',
            'payload' => ['update_id' => 3002],
            'status' => 'completed',
        ]);
        $run = AiRun::query()->create([
            'telegram_update_id' => $sourceUpdate->id,
            'provider' => 'openai',
            'model' => 'gpt-5.4',
            'status' => 'completed',
            'prompt' => 'Find a laptop',
            'started_at' => now(),
            'completed_at' => now(),
        ]);
        // The search's own text, written as research writes it: approval may clean it, a person's text it would not.
        $draft = ProductDraft::withSearchText(fn (): ProductDraft => ProductDraft::query()->create([
            'telegram_update_id' => $sourceUpdate->id,
            'ai_run_id' => $run->id,
            'requested_by_telegram_user_id' => '12345',
            'title' => 'Lenovo Legion',
            'brand' => 'Lenovo',
            'model' => 'Legion',
            'description' => "Closest product found for the user's request. This is a family-level match rather than one exact SKU.",
            'specifications' => [
                ['name' => 'RAM', 'value' => '32 GB DDR5'],
            ],
            'sources' => [['title' => 'Store', 'url' => 'https://example.com/product']],
            'image_urls' => ['https://example.com/product.jpg'],
            'confidence' => 0.8,
            'primary_source_url' => 'https://example.com/product',
            'specifications_reconciled_source_url' => 'https://example.com/product',
        ]));
        Storage::disk('public')->put("drafts/{$draft->id}/photo-1.webp", $this->jpeg());
        $draft->media()->create([
            'disk' => 'public',
            'path' => "drafts/{$draft->id}/photo-1.webp",
            'source_url' => 'https://example.com/product.jpg',
            'role' => 'primary',
            'mime_type' => 'image/webp',
            'width' => 900,
            'height' => 700,
            'file_size' => 1024,
            'checksum' => hash('sha256', 'approve-'.$draft->id),
            'verification_status' => 'verified',
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3003,
            'callback_query' => [
                'id' => 'callback-1',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:approve:{$draft->id}",
                'message' => [
                    'message_id' => 72,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        $this->assertDatabaseHas('product_drafts', [
            'id' => $draft->id,
            'status' => 'approved',
        ]);
        $this->assertDatabaseHas('products', [
            'title' => 'Lenovo Legion',
            'status' => 'published',
            'is_active' => true,
        ]);
        $product = Product::query()->where('title', 'Lenovo Legion')->firstOrFail();
        $this->assertStringNotContainsString('Closest', (string) $product->description);
        $this->assertStringContainsString('RAM: 32 GB DDR5', (string) $product->description);
        $this->assertStringContainsString('family-level match', (string) $draft->fresh()->research_notes);
        $this->assertDatabaseHas('product_variants', [
            'name' => 'Базовая конфигурация',
            'is_default' => true,
            'is_active' => true,
        ]);
        $this->assertNotNull($draft->fresh()->approved_product_id);
        $this->assertNotNull($draft->fresh()->approved_variant_id);
        $this->assertDatabaseHas('brands', ['name' => 'Lenovo', 'slug' => 'lenovo']);
        $this->assertDatabaseHas('attribute_values', [
            'product_variant_id' => $draft->fresh()->approved_variant_id,
            'value' => '32 GB DDR5',
            'numeric_value' => 32,
            'unit' => 'GB',
        ]);
        $this->assertDatabaseHas('product_sources', [
            'product_draft_id' => $draft->id,
            'url' => 'https://example.com/product',
        ]);
        $this->assertDatabaseCount('product_media', 0);
        Queue::assertPushed(StoreProductImages::class, fn (StoreProductImages $job): bool => $job->draftId === $draft->id);
        $this->assertDatabaseHas('telegram_updates', [
            'update_id' => 3003,
            'status' => 'completed',
        ]);
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/answerCallbackQuery')
            && $request['callback_query_id'] === 'callback-1'
        );
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/editMessageReplyMarkup')
            && $request['reply_markup']['inline_keyboard'] === []
        );
        Http::assertNotSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/sendMessage'));
    }

    public function test_photo_button_opens_one_menu_for_all_three_per_photo_verbs(): void
    {
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3120,
            'callback_query' => [
                'id' => 'callback-photo-menu',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:photos:{$draft->id}",
                'message' => [
                    'message_id' => 86,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        Http::assertSent(function (ClientRequest $request) use ($draft): bool {
            if (! str_ends_with($request->url(), '/sendMessage')) {
                return false;
            }

            $callbacks = collect(data_get($request['reply_markup'] ?? [], 'inline_keyboard', []))
                ->flatten(1)
                ->pluck('callback_data')
                ->all();

            return str_contains((string) ($request['text'] ?? ''), "Фотографии черновика #{$draft->id}")
                && in_array("draft:enhance:{$draft->id}", $callbacks, true)
                && in_array("draft:replace:{$draft->id}", $callbacks, true)
                && in_array("draft:delete:{$draft->id}", $callbacks, true)
                && in_array("draft:unmark:{$draft->id}", $callbacks, true);
        });
    }

    public function test_a_partial_gallery_surfaces_the_hint_retrain_button_on_the_main_card(): void
    {
        // The operator's hint is the most useful thing they can give exactly
        // when the extraction fell short, so it must not stay two taps deep
        // behind "Источник" in that case.
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();
        $draft->update(['gallery_status' => 'partial']);

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3121,
            'callback_query' => [
                'id' => 'callback-review-partial',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:review:{$draft->id}",
                'message' => [
                    'message_id' => 87,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        Http::assertSent(function (ClientRequest $request) use ($draft): bool {
            if (! str_ends_with($request->url(), '/sendMessage')) {
                return false;
            }

            $callbacks = collect(data_get($request['reply_markup'] ?? [], 'inline_keyboard', []))
                ->flatten(1)
                ->pluck('callback_data')
                ->all();

            return in_array("draft:source-hint:{$draft->id}", $callbacks, true);
        });
    }

    public function test_a_complete_gallery_keeps_retraining_out_of_the_main_card(): void
    {
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();
        $draft->update(['gallery_status' => 'complete']);

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3122,
            'callback_query' => [
                'id' => 'callback-review-complete',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:review:{$draft->id}",
                'message' => [
                    'message_id' => 88,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        Http::assertSent(function (ClientRequest $request) use ($draft): bool {
            if (! str_ends_with($request->url(), '/sendMessage')) {
                return false;
            }

            $callbacks = collect(data_get($request['reply_markup'] ?? [], 'inline_keyboard', []))
                ->flatten(1)
                ->pluck('callback_data')
                ->all();

            return in_array("draft:add:{$draft->id}", $callbacks, true)
                && ! in_array("draft:source-hint:{$draft->id}", $callbacks, true);
        });
    }

    public function test_an_unreconciled_specifications_note_warns_in_the_same_caption_an_admin_approves_from(): void
    {
        // Structured column, not a Filament-only free-text field - nobody
        // approves drafts in Filament, Telegram is. A warning that never
        // reaches this caption is not a review signal, it is a note nobody
        // will ever read.
        $draft = $this->pendingDraftWithMedia();
        $draft->update([
            'gallery_status' => 'partial',
            'gallery_search_stop_reason' => 'specifications_unreconciled',
            'specifications_reconciled_source_url' => null,
        ]);

        $caption = (new ReflectionMethod(DraftTelegramPresenter::class, 'caption'))
            ->invoke(app(DraftTelegramPresenter::class), $draft->fresh(), '');

        $this->assertStringContainsString('сверка не завершена', $caption);
        $this->assertStringNotContainsString('готов к добавлению', $caption);
        $this->assertStringNotContainsString('полный цикл завершён', $caption);
        foreach (['specifications_unreconciled', 'time_budget', 'cost_budget', null] as $reason) {
            $draft->update(['gallery_search_stop_reason' => $reason]);
            $markup = (new ReflectionMethod(DraftTelegramPresenter::class, 'controlMarkup'))
                ->invoke(app(DraftTelegramPresenter::class), $draft->fresh());
            $callbacks = collect($markup['inline_keyboard'])->flatten(1)->pluck('callback_data')->all();
            $this->assertNotContains("draft:add:{$draft->id}", $callbacks);
            if (in_array($reason, ['time_budget', 'cost_budget'], true)) {
                $this->assertContains("draft:continue-search:{$draft->id}", $callbacks);
            } else {
                $this->assertNotContains("draft:continue-search:{$draft->id}", $callbacks);
            }
            $this->assertContains("draft:reject:{$draft->id}", $callbacks);
        }
    }

    public function test_a_normal_partial_gallery_does_not_add_the_reconciliation_warning(): void
    {
        $draft = $this->pendingDraftWithMedia();
        $draft->update(['gallery_status' => 'partial', 'gallery_search_stop_reason' => 'exhausted']);
        $caption = (new ReflectionMethod(DraftTelegramPresenter::class, 'caption'))
            ->invoke(app(DraftTelegramPresenter::class), $draft->fresh(), '');
        $this->assertStringContainsString('готов к добавлению', $caption);
    }

    public function test_unfinished_card_sends_checked_photo_preview_without_publication_or_manual_reconciliation_button(): void
    {
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();
        $draft->update(['specifications_reconciled_source_url' => null,
            'gallery_search_stop_reason' => 'specifications_unreconciled']);

        app(DraftTelegramPresenter::class)->sendReview(app(TelegramClient::class), '98765', $draft);

        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/sendMediaGroup'));
        Http::assertSent(function (ClientRequest $request) use ($draft): bool {
            if (! str_ends_with($request->url(), '/sendMessage')) {
                return false;
            }
            $markup = $request['reply_markup'] ?? [];
            $markup = is_string($markup) ? json_decode($markup, true) : $markup;
            $buttons = collect($markup['inline_keyboard'] ?? [])->flatten(1);

            return str_contains((string) $request['text'], 'Частичный результат поиска #'.$draft->id)
                && ! str_contains((string) $request['text'], 'готов к добавлению')
                // Operator decision 2026-10-19: checked photos may be accepted as they are.
                && $buttons->pluck('callback_data')->all() === ["draft:asis:{$draft->id}", "draft:edit:{$draft->id}", "draft:reject:{$draft->id}"];
        });
        $this->assertSame(3, $draft->media()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_normal_partial_gallery_keeps_its_existing_warning_behavior(): void
    {
        $draft = $this->pendingDraftWithMedia();
        $draft->update([
            'gallery_status' => 'partial',
            'gallery_search_stop_reason' => 'exhausted',
        ]);

        $caption = (new ReflectionMethod(DraftTelegramPresenter::class, 'caption'))
            ->invoke(app(DraftTelegramPresenter::class), $draft->fresh(), '');

        $this->assertStringNotContainsString('Характеристики ещё сверяются с источником фото', $caption);
    }

    public function test_enhance_button_opens_numbered_draft_photo_selection(): void
    {
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3101,
            'callback_query' => [
                'id' => 'callback-enhance-menu',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:enhance:{$draft->id}",
                'message' => [
                    'message_id' => 80,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) ($request['text'] ?? ''), "Какое фото черновика #{$draft->id}")
            && data_get($request['reply_markup'] ?? [], 'inline_keyboard.0.0.text') === '1️⃣'
            && str_starts_with(
                (string) data_get($request['reply_markup'] ?? [], 'inline_keyboard.0.0.callback_data'),
                "draft:enhance-photo:{$draft->id}:",
            ));
    }

    public function test_replace_button_photo_selection_offers_an_all_photos_restage_shortcut(): void
    {
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3102,
            'callback_query' => [
                'id' => 'callback-replace-menu',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:replace:{$draft->id}",
                'message' => [
                    'message_id' => 80,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        Http::assertSent(function (ClientRequest $request) use ($draft): bool {
            if (! str_ends_with($request->url(), '/sendMessage')) {
                return false;
            }
            $rows = data_get($request['reply_markup'] ?? [], 'inline_keyboard', []);
            $allPhotosRow = collect($rows)->flatten(1)->firstWhere('callback_data', "draft:restage:{$draft->id}");

            return $allPhotosRow !== null && $allPhotosRow['text'] === '🔁 Все фото';
        });
    }

    public function test_menu_transitions_reuse_the_existing_control_message_instead_of_piling_up(): void
    {
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();
        $draft->forceFill(['telegram_control_message_ids' => [80]])->save();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3103,
            'callback_query' => [
                'id' => 'callback-replace-menu-reuse',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:replace:{$draft->id}",
                'message' => [
                    'message_id' => 80,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/editMessageText')
            && (int) $request['message_id'] === 80
            && str_contains((string) ($request['text'] ?? ''), "Какое фото черновика #{$draft->id}"));
        Http::assertNotSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) ($request['text'] ?? ''), "Какое фото черновика #{$draft->id}"));
        $this->assertSame([80], $draft->fresh()->telegram_control_message_ids);

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3104,
            'callback_query' => [
                'id' => 'callback-review-back',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:review:{$draft->id}",
                'message' => [
                    'message_id' => 80,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/editMessageText')
            && (int) $request['message_id'] === 80
            && str_contains((string) ($request['text'] ?? ''), "Итого: черновик #{$draft->id}"));
        $this->assertSame([80], $draft->fresh()->telegram_control_message_ids);
    }

    public function test_rejecting_a_draft_edits_the_review_post_in_place_instead_of_posting_a_new_message(): void
    {
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();
        $draft->forceFill([
            'telegram_review_chat_id' => '98765',
            'telegram_review_message_ids' => [77],
            'telegram_review_has_media' => true,
            'telegram_review_caption' => "🆕 Черновик #{$draft->id} готов к добавлению\n\nSome details.",
            'telegram_control_message_ids' => [80],
        ])->save();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3105,
            'callback_query' => [
                'id' => 'callback-reject',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:reject:{$draft->id}",
                'message' => [
                    'message_id' => 80,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        $state = app(DraftTelegramInteractionState::class)->get('98765', '12345');
        $this->assertSame('pending_review', $draft->fresh()->status);
        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3106,
            'callback_query' => [
                'id' => 'callback-confirm-reject',
                'from' => ['id' => 12345],
                'data' => "draft:confirm:{$draft->id}:{$state['token']}",
                'message' => ['message_id' => 80, 'chat' => ['id' => 98765]],
            ],
        ], $this->headers())->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/editMessageCaption')
            && (int) $request['message_id'] === 77
            && str_starts_with((string) ($request['caption'] ?? ''), "✖ Черновик #{$draft->id} отклонён."));
        Http::assertNotSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) ($request['text'] ?? ''), 'отклонён'));
        $this->assertSame('rejected', $draft->fresh()->status);
    }

    public function test_a_new_review_response_clears_the_stale_control_message_instead_of_reusing_it(): void
    {
        $draft = $this->pendingDraftWithMedia();
        $draft->forceFill(['telegram_control_message_ids' => [555]])->save();

        $lifecycle = app(DraftTelegramMessageLifecycle::class);
        $telegram = app(TelegramClient::class);

        $lifecycle->rememberReviewResponse($telegram, $draft, '98765', [
            'ok' => true,
            'result' => [['message_id' => 950], ['message_id' => 951]],
        ], true, 'caption');

        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/deleteMessages')
            && in_array(555, $request['message_ids'] ?? [], true));

        $fresh = $draft->fresh();
        $this->assertSame([], $fresh->telegram_control_message_ids);
        $this->assertSame([950, 951], $fresh->telegram_review_message_ids);
    }

    /** Operator, 2026-11-08: a watermark comes off through the same photo menu, by the image model. */
    public function test_a_shops_watermark_comes_off_a_chosen_draft_photo_from_the_photo_menu(): void
    {
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();
        $media = $draft->media()->orderByDesc('is_primary')->orderBy('sort_order')->firstOrFail();

        $this->postJson('/api/telegram/webhook', ['update_id' => 3201, 'callback_query' => [
            'id' => 'callback-unmark-menu', 'from' => ['id' => 12345, 'username' => 'admin'],
            'data' => "draft:unmark:{$draft->id}", 'message' => ['message_id' => 80, 'chat' => ['id' => 98765]],
        ]], $this->headers())->assertOk();
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) ($request['text'] ?? ''), "Какое фото черновика #{$draft->id} очистить от водяного знака")
            && str_starts_with((string) data_get($request['reply_markup'] ?? [], 'inline_keyboard.0.0.callback_data'), "draft:unmark-photo:{$draft->id}:"));

        $this->postJson('/api/telegram/webhook', ['update_id' => 3202, 'callback_query' => [
            'id' => 'callback-unmark-photo', 'from' => ['id' => 12345, 'username' => 'admin'],
            'data' => "draft:unmark-photo:{$draft->id}:{$media->id}", 'message' => ['message_id' => 81, 'chat' => ['id' => 98765]],
        ]], $this->headers())->assertOk();
        $this->confirmPendingAction($draft);

        Queue::assertPushed(ProcessDraftPhotoActions::class, fn (ProcessDraftPhotoActions $job): bool => $job->draftId === $draft->id
            && data_get($job->actions, '0.action') === 'unmark' && data_get($job->actions, '0.media_id') === $media->id);
        $this->assertDatabaseHas('ai_operations', ['action' => 'unmark_draft_photo', 'target_id' => $media->id, 'status' => 'running']);
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) ($request['text'] ?? ''), 'Убираю водяной знак с фото 1'));
    }

    public function test_selecting_a_draft_photo_queues_enhancement_and_reports_progress(): void
    {
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();
        $media = $draft->media()->orderBy('sort_order')->firstOrFail();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3102,
            'callback_query' => [
                'id' => 'callback-enhance-photo',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:enhance-photo:{$draft->id}:{$media->id}",
                'message' => [
                    'message_id' => 81,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        $this->confirmPendingAction($draft);
        Queue::assertPushed(ProcessDraftPhotoActions::class, fn (ProcessDraftPhotoActions $job): bool => $job->draftId === $draft->id
            && data_get($job->actions, '0.action') === 'enhance'
            && data_get($job->actions, '0.media_id') === $media->id
            && $job->chatId === '98765');
        $this->assertDatabaseHas('ai_operations', [
            'action' => 'enhance_draft_photo',
            'target_id' => $media->id,
            'status' => 'running',
        ]);
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) ($request['text'] ?? ''), 'Улучшаю фото 1'));
    }

    public function test_retrain_source_button_queues_ai_recipe_training(): void
    {
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3103,
            'callback_query' => [
                'id' => 'callback-retrain-source',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:retrain:{$draft->id}",
                'message' => [
                    'message_id' => 82,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        $this->confirmPendingAction($draft);
        Queue::assertPushed(TrainDraftGalleryRecipe::class, fn (TrainDraftGalleryRecipe $job): bool => $job->draftId === $draft->id
            && $job->chatId === '98765');
    }

    public function test_source_button_opens_the_source_submenu(): void
    {
        $draft = $this->pendingDraftWithMedia();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3300,
            'callback_query' => [
                'id' => 'callback-source-menu',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:source:{$draft->id}",
                'message' => [
                    'message_id' => 82,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) ($request['text'] ?? ''), 'amazon.com')
            && data_get($request['reply_markup'] ?? [], 'inline_keyboard.0.0.callback_data') === "draft:source-retrain:{$draft->id}"
            && data_get($request['reply_markup'] ?? [], 'inline_keyboard.1.0.callback_data') === "draft:source-hint:{$draft->id}"
            && data_get($request['reply_markup'] ?? [], 'inline_keyboard.2.0.callback_data') === "draft:source-block:{$draft->id}");
    }

    public function test_source_submenu_retrain_button_queues_ai_recipe_training(): void
    {
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3301,
            'callback_query' => [
                'id' => 'callback-source-retrain',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:source-retrain:{$draft->id}",
                'message' => [
                    'message_id' => 82,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        $this->confirmPendingAction($draft);
        Queue::assertPushed(TrainDraftGalleryRecipe::class, fn (TrainDraftGalleryRecipe $job): bool => $job->draftId === $draft->id
            && $job->chatId === '98765'
            && $job->hint === null);
    }

    public function test_source_hint_button_captures_the_next_message_as_a_hint_instead_of_a_new_search(): void
    {
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3302,
            'callback_query' => [
                'id' => 'callback-source-hint',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:source-hint:{$draft->id}",
                'message' => [
                    'message_id' => 82,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3303,
            'message' => [
                'message_id' => 83,
                'from' => ['id' => 12345, 'username' => 'admin'],
                'chat' => ['id' => 98765],
                'text' => 'На странице таблица с разными моделями, фото путается.',
            ],
        ], $this->headers())->assertOk();

        Queue::assertNotPushed(ProcessTelegramMessage::class);
        $this->confirmPendingAction($draft);
        Queue::assertPushed(
            TrainDraftGalleryRecipe::class,
            fn (TrainDraftGalleryRecipe $job): bool => $job->draftId === $draft->id
                && $job->chatId === '98765'
                && $job->hint === 'На странице таблица с разными моделями, фото путается.',
        );
    }

    public function test_a_plain_search_after_the_hint_window_expires_is_not_swallowed_as_a_hint(): void
    {
        Queue::fake();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3304,
            'message' => [
                'message_id' => 84,
                'from' => ['id' => 12345, 'username' => 'admin'],
                'chat' => ['id' => 98765],
                'text' => 'Найди ASUS Vivobook 16',
            ],
        ], $this->headers())->assertOk();

        Queue::assertPushed(ProcessTelegramMessage::class);
        Queue::assertNotPushed(TrainDraftGalleryRecipe::class);
    }

    public function test_source_block_button_asks_for_confirmation_before_blocking_the_domain(): void
    {
        $draft = $this->pendingDraftWithMedia();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3305,
            'callback_query' => [
                'id' => 'callback-source-block-prompt',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:source-block:{$draft->id}",
                'message' => [
                    'message_id' => 82,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        $this->assertDatabaseMissing('product_gallery_recipes', ['domain' => 'amazon.com']);
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) ($request['text'] ?? ''), 'amazon.com')
            && str_starts_with(data_get($request['reply_markup'] ?? [], 'inline_keyboard.0.0.callback_data', ''), "draft:confirm:{$draft->id}:"));
    }

    public function test_source_block_confirm_blocks_the_domain_for_all_future_searches(): void
    {
        $draft = $this->pendingDraftWithMedia();
        $state = app(DraftTelegramInteractionState::class)->remember('98765', '12345', $draft, 'confirmation', [
            'callback' => "draft:source-block-confirm:{$draft->id}", 'host' => 'amazon.com',
        ]);

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3306,
            'callback_query' => [
                'id' => 'callback-source-block-confirm',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:confirm:{$draft->id}:{$state['token']}",
                'message' => [
                    'message_id' => 82,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        $this->assertDatabaseHas('product_gallery_recipes', [
            'domain' => 'amazon.com',
            'path_pattern' => '*',
            'source_blocked' => true,
            'status' => 'disabled',
        ]);
    }

    public function test_source_block_cancel_leaves_the_domain_untouched(): void
    {
        $draft = $this->pendingDraftWithMedia();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3307,
            'callback_query' => [
                'id' => 'callback-source-block-cancel',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:source-block-cancel:{$draft->id}",
                'message' => [
                    'message_id' => 82,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        $this->assertDatabaseMissing('product_gallery_recipes', ['domain' => 'amazon.com']);
    }

    public function test_search_cancel_button_marks_the_update_and_strips_its_own_keyboard(): void
    {
        $searching = TelegramUpdate::query()->create([
            'update_id' => 3200,
            'telegram_user_id' => '12345',
            'chat_id' => '98765',
            'text' => 'Acer Nitro V16',
            'payload' => [],
            'status' => 'processing',
        ]);

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3201,
            'callback_query' => [
                'id' => 'callback-cancel-search',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "search:cancel:{$searching->id}",
                'message' => [
                    'message_id' => 90,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        $this->assertNotNull($searching->fresh()->cancel_requested_at);
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/answerCallbackQuery')
            && $request['callback_query_id'] === 'callback-cancel-search');
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/editMessageReplyMarkup')
            && (int) $request['message_id'] === 90
            && $request['reply_markup']['inline_keyboard'] === []);
    }

    public function test_search_cancel_button_on_an_already_finished_search_does_nothing_harmful(): void
    {
        $finished = TelegramUpdate::query()->create([
            'update_id' => 3202,
            'telegram_user_id' => '12345',
            'chat_id' => '98765',
            'text' => 'Acer Nitro V16',
            'payload' => [],
            'status' => 'completed',
            'processed_at' => now(),
        ]);

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3203,
            'callback_query' => [
                'id' => 'callback-cancel-late',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "search:cancel:{$finished->id}",
                'message' => [
                    'message_id' => 91,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        $this->assertNull($finished->fresh()->cancel_requested_at);
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/answerCallbackQuery')
            && str_contains((string) $request['text'], 'уже завершён'));
    }

    public function test_budget_stopped_draft_shows_continue_search_instead_of_generic_top_up(): void
    {
        $draft = $this->pendingDraftWithMedia();
        $draft->update(['gallery_search_stop_reason' => 'cost_budget']);

        app(DraftTelegramPresenter::class)
            ->sendControls(app(TelegramClient::class), '98765', $draft);

        Http::assertSent(function (ClientRequest $request) use ($draft): bool {
            if (! str_ends_with($request->url(), '/sendMessage')) {
                return false;
            }

            $buttons = collect(data_get($request['reply_markup'] ?? [], 'inline_keyboard', []))->flatten(1);
            $continue = $buttons->firstWhere('callback_data', "draft:continue-search:{$draft->id}");

            return $continue !== null
                && str_contains((string) $continue['text'], '$0.50')
                && $buttons->firstWhere('callback_data', "draft:findmore:{$draft->id}") === null;
        });
    }

    public function test_budget_stopped_zero_photo_draft_only_offers_continue_source_and_cancel(): void
    {
        $draft = $this->pendingDraftWithMedia();
        $draft->media()->delete();
        $draft->update(['gallery_search_stop_reason' => 'time_budget']);

        app(DraftTelegramPresenter::class)
            ->sendControls(app(TelegramClient::class), '98765', $draft->fresh());

        Http::assertSent(function (ClientRequest $request) use ($draft): bool {
            if (! str_ends_with($request->url(), '/sendMessage')) {
                return false;
            }

            $callbacks = collect(data_get($request['reply_markup'] ?? [], 'inline_keyboard', []))
                ->flatten(1)
                ->pluck('callback_data')
                ->all();

            return in_array("draft:continue-search:{$draft->id}", $callbacks, true)
                && in_array("draft:source:{$draft->id}", $callbacks, true)
                && in_array("draft:reject:{$draft->id}", $callbacks, true)
                && ! in_array("draft:add:{$draft->id}", $callbacks, true)
                && ! in_array("draft:enhance:{$draft->id}", $callbacks, true)
                && ! in_array("draft:replace:{$draft->id}", $callbacks, true)
                && ! in_array("draft:delete:{$draft->id}", $callbacks, true);
        });
    }

    public function test_continue_search_callback_removes_old_review_ui_and_queues_resume_job(): void
    {
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();
        $draft->forceFill([
            'gallery_search_stop_reason' => 'cost_budget',
            'telegram_review_chat_id' => '98765',
            'telegram_review_message_ids' => [81, 82, 83],
            'telegram_control_message_ids' => [84],
        ])->save();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3401,
            'callback_query' => [
                'id' => 'callback-continue-search',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:continue-search:{$draft->id}",
                'message' => [
                    'message_id' => 84,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        $this->confirmPendingAction($draft);
        Queue::assertPushed(ContinueDraftGallerySearch::class, fn (ContinueDraftGallerySearch $job): bool => $job->draftId === $draft->id && $job->chatId === '98765'
        );
        $fresh = $draft->fresh();
        $this->assertSame([], $fresh->telegram_review_message_ids);
        $this->assertSame([], $fresh->telegram_control_message_ids);
        $this->assertNull($fresh->telegram_review_finalized_at);
        $this->assertSame(3, $fresh->media()->count());
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/answerCallbackQuery')
            && $request['callback_query_id'] === 'callback-continue-search');
    }

    public function test_stale_draft_button_cannot_target_a_new_draft_that_reused_the_same_id(): void
    {
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();
        $draft->forceFill([
            'gallery_search_stop_reason' => 'cost_budget',
            'telegram_review_chat_id' => '98765',
            'telegram_control_message_ids' => [184],
        ])->save();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3403,
            'callback_query' => [
                'id' => 'callback-stale-draft',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => 'draft:continue-search:'.$draft->id,
                // Same numeric draft id, but a button from an older Telegram
                // control message. This is exactly what happened after a
                // test cleanup reset SQLite's product_drafts sequence.
                'message' => [
                    'message_id' => 84,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        Queue::assertNotPushed(ContinueDraftGallerySearch::class);
        $this->assertSame([184], $draft->fresh()->telegram_control_message_ids);
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/answerCallbackQuery')
            && $request['callback_query_id'] === 'callback-stale-draft'
            && str_contains((string) ($request['text'] ?? ''), 'устарела'));
    }

    public function test_exhausted_draft_shows_continue_search_without_a_cost_label(): void
    {
        // "exhausted" means every known/discovered source was tried and none
        // hit the money or time limit - unlike cost_budget/time_budget there
        // is no fresh spend being authorized by the button, so it must not
        // claim one.
        $draft = $this->pendingDraftWithMedia();
        $draft->media()->delete();
        $draft->update(['gallery_search_stop_reason' => 'exhausted']);

        app(DraftTelegramPresenter::class)
            ->sendControls(app(TelegramClient::class), '98765', $draft->fresh());

        Http::assertSent(function (ClientRequest $request) use ($draft): bool {
            if (! str_ends_with($request->url(), '/sendMessage')) {
                return false;
            }

            $buttons = collect(data_get($request['reply_markup'] ?? [], 'inline_keyboard', []))->flatten(1);
            $continue = $buttons->firstWhere('callback_data', "draft:continue-search:{$draft->id}");

            return $continue !== null && ! str_contains((string) $continue['text'], '$');
        });
    }

    public function test_exhausted_draft_continue_search_callback_is_accepted(): void
    {
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();
        $draft->forceFill([
            'gallery_search_stop_reason' => 'exhausted',
            'telegram_review_chat_id' => '98765',
            'telegram_review_message_ids' => [81, 82, 83],
            'telegram_control_message_ids' => [84],
        ])->save();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3402,
            'callback_query' => [
                'id' => 'callback-continue-search-exhausted',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:continue-search:{$draft->id}",
                'message' => [
                    'message_id' => 84,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        $this->confirmPendingAction($draft);
        Queue::assertPushed(ContinueDraftGallerySearch::class, fn (ContinueDraftGallerySearch $job): bool => $job->draftId === $draft->id && $job->chatId === '98765'
        );
    }

    public function test_interrupted_draft_shows_paused_message_instead_of_ready(): void
    {
        // images_staged_at stays null only when the gallery search never
        // finished a single pass at all (e.g. the owning job was killed by
        // its own timeout mid-search) - as opposed to a normal run that
        // finished and decided there was nothing left to try. This must
        // never be shown to the user as "готов к добавлению" with 0 photos.
        $draft = $this->pendingDraftWithMedia();
        $draft->media()->delete();
        $draft->forceFill(['images_staged_at' => null])->save();

        app(DraftTelegramPresenter::class)
            ->sendReview(app(TelegramClient::class), '98765', $draft->fresh());

        Http::assertSent(function (ClientRequest $request) use ($draft): bool {
            if (! str_ends_with($request->url(), '/sendMessage')) {
                return false;
            }

            $text = (string) ($request['text'] ?? '');

            return str_contains($text, "Черновик #{$draft->id}: поиск фотографий приостановлен")
                && str_contains($text, 'прервался технической ошибкой')
                && ! str_contains($text, 'готов к добавлению');
        });
    }

    public function test_interrupted_draft_continue_search_callback_is_accepted(): void
    {
        // The button must stay usable even without a recognized stop reason
        // set, so a stuck draft is never left with no manual way forward
        // while automatic recovery is still pending.
        Queue::fake();
        $draft = $this->pendingDraftWithMedia();
        $draft->media()->delete();
        $draft->forceFill([
            'images_staged_at' => null,
            'gallery_search_stop_reason' => null,
            'telegram_review_chat_id' => '98765',
            'telegram_review_message_ids' => [81, 82, 83],
            'telegram_control_message_ids' => [84],
        ])->save();

        $this->postJson('/api/telegram/webhook', [
            'update_id' => 3403,
            'callback_query' => [
                'id' => 'callback-continue-search-interrupted',
                'from' => ['id' => 12345, 'username' => 'admin'],
                'data' => "draft:continue-search:{$draft->id}",
                'message' => [
                    'message_id' => 84,
                    'chat' => ['id' => 98765],
                ],
            ],
        ], $this->headers())->assertOk();

        $this->confirmPendingAction($draft);
        Queue::assertPushed(ContinueDraftGallerySearch::class, fn (ContinueDraftGallerySearch $job): bool => $job->draftId === $draft->id && $job->chatId === '98765'
        );
    }

    private function pendingDraftWithMedia(): ProductDraft
    {
        $sourceUpdate = TelegramUpdate::query()->create([
            'update_id' => random_int(10000, 90000),
            'telegram_user_id' => '12345',
            'chat_id' => '98765',
            'message_id' => 79,
            'text' => 'Find exact product',
            'payload' => [],
            'status' => 'completed',
        ]);
        $run = AiRun::query()->create([
            'telegram_update_id' => $sourceUpdate->id,
            'provider' => 'openai',
            'model' => 'gpt-5-mini',
            'status' => 'completed',
            'prompt' => 'Find exact product',
            'started_at' => now(),
            'completed_at' => now(),
        ]);
        $draft = ProductDraft::query()->create([
            'telegram_update_id' => $sourceUpdate->id,
            'ai_run_id' => $run->id,
            'requested_by_telegram_user_id' => '12345',
            'title' => 'MSI Aegis Exact',
            'brand' => 'MSI',
            'model' => 'Aegis Exact',
            'color' => 'Black',
            'description' => 'Exact product description.',
            'specifications' => [],
            'sources' => [['title' => 'Amazon', 'url' => 'https://amazon.com/dp/EXACT', 'type' => 'marketplace']],
            'primary_source_url' => 'https://amazon.com/dp/EXACT',
            'specifications_reconciled_source_url' => 'https://amazon.com/dp/EXACT',
            'image_urls' => [],
            'images_staged_at' => now(),
            'confidence' => 0.95,
        ]);

        foreach (range(1, 3) as $position) {
            $path = "drafts/{$draft->id}/photo-{$position}.webp";
            Storage::disk('public')->put($path, "photo-{$position}");
            $draft->media()->create([
                'disk' => 'public',
                'path' => $path,
                'source_url' => "https://images.example/photo-{$position}.jpg",
                'role' => $position === 1 ? 'primary' : 'secondary',
                'mime_type' => 'image/webp',
                'checksum' => hash('sha256', "photo-{$position}"),
                'verification_status' => 'verified',
                'sort_order' => $position - 1,
                'is_primary' => $position === 1,
            ]);
        }

        return $draft;
    }

    private function confirmPendingAction(ProductDraft $draft): void
    {
        Queue::assertNothingPushed();
        $state = app(DraftTelegramInteractionState::class)->get('98765', '12345');
        $this->assertNotNull($state);
        $this->postJson('/api/telegram/webhook', [
            'update_id' => 990001,
            'callback_query' => [
                'id' => 'confirmed-action',
                'from' => ['id' => 12345],
                'data' => "draft:confirm:{$draft->id}:{$state['token']}",
                'message' => ['message_id' => $draft->fresh()->telegram_control_message_ids[0] ?? 82, 'chat' => ['id' => 98765]],
            ],
        ], $this->headers())->assertOk();
    }

    private function headers(): array
    {
        return ['X-Telegram-Bot-Api-Secret-Token' => 'test-secret'];
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(900, 700);
        $background = imagecolorallocate($image, 240, 240, 240);
        $foreground = imagecolorallocate($image, 20, 30, 40);
        imagefill($image, 0, 0, $background);
        imagefilledrectangle($image, 140, 120, 760, 580, $foreground);
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = ob_get_clean();
        imagedestroy($image);

        return $jpeg;
    }
}
