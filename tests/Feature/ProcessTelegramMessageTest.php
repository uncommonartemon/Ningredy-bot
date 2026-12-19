<?php

namespace Tests\Feature;

use App\Ai\Agents\ProductResearchAgent;
use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\ResearchProduct;
use App\Jobs\ContinueDraftGallerySearch;
use App\Jobs\ProcessTelegramMessage;
use App\Models\AiRun;
use App\Models\AppSetting;
use App\Models\AttributeDefinition;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\ProductVariant;
use App\Models\TelegramChatState;
use App\Models\TelegramUpdate;
use App\Services\Ai\AiErrorPresenter;
use App\Services\Ai\AiSettings;
use App\Services\Ai\ProductSearchCostBudget;
use App\Services\Ai\ProductSearchTimeBudget;
use App\Services\Products\ProductIdentityKey;
use App\Services\Products\ProductImageResolver;
use App\Services\Products\ProductImageStorage;
use App\Services\Telegram\TelegramClient;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response as HttpClientResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Tools\Request;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProcessTelegramMessageTest extends TestCase
{
    use RefreshDatabase;

    public function test_server_assistant_replies_to_telegram_and_records_the_run(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        ServerAssistantAgent::fake([[
            'response_type' => 'answer',
            'message' => 'Сервер работает нормально.',
            'draft_id' => null,
            'product_ids' => [],
            'operation_ids' => [],
        ]]);
        $update = $this->update();

        (new ProcessTelegramMessage($update->id))->handle(
            app(TelegramClient::class),
            app(AiErrorPresenter::class),
        );

        $this->assertDatabaseHas('ai_runs', ['telegram_update_id' => $update->id, 'status' => 'completed']);
        $this->assertDatabaseHas('telegram_updates', ['id' => $update->id, 'status' => 'completed']);
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === '98765'
            && $request['text'] === 'Сервер работает нормально.');
    }

    public function test_a_conversation_left_over_from_a_previous_server_boot_starts_fresh(): void
    {
        config(['services.telegram.bot_token' => 'test-token', 'app.boot_id' => 'boot-current']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        ServerAssistantAgent::fake([[
            'response_type' => 'answer',
            'message' => 'Привет!',
            'draft_id' => null,
            'product_ids' => [],
            'operation_ids' => [],
        ]]);
        $update = $this->update();
        TelegramChatState::query()->create([
            'chat_id' => $update->chat_id,
            'telegram_user_id' => $update->telegram_user_id,
            'conversation_id' => 'stale-conversation-from-before-restart',
            'boot_id' => 'boot-previous',
        ]);

        (new ProcessTelegramMessage($update->id))->handle(
            app(TelegramClient::class),
            app(AiErrorPresenter::class),
        );

        $state = TelegramChatState::query()->where('chat_id', $update->chat_id)->firstOrFail();
        $this->assertSame('boot-current', $state->boot_id);
        // ServerAssistantAgent::fake() has no persistent conversation of its
        // own, so a genuinely fresh conversation_id from this run would be
        // null too - the point being proven is that the stale one is gone,
        // not resolved to some particular new value.
        $this->assertNull($state->conversation_id);
    }

    public function test_a_conversation_from_the_current_server_boot_is_left_untouched(): void
    {
        config(['services.telegram.bot_token' => 'test-token', 'app.boot_id' => 'boot-current']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        ServerAssistantAgent::fake([[
            'response_type' => 'answer',
            'message' => 'Привет!',
            'draft_id' => null,
            'product_ids' => [],
            'operation_ids' => [],
        ]]);
        $update = $this->update();
        TelegramChatState::query()->create([
            'chat_id' => $update->chat_id,
            'telegram_user_id' => $update->telegram_user_id,
            'conversation_id' => 'same-boot-conversation',
            'boot_id' => 'boot-current',
        ]);

        (new ProcessTelegramMessage($update->id))->handle(
            app(TelegramClient::class),
            app(AiErrorPresenter::class),
        );

        $state = TelegramChatState::query()->where('chat_id', $update->chat_id)->firstOrFail();
        $this->assertSame('same-boot-conversation', $state->conversation_id);
    }

    public function test_ready_draft_is_sent_as_one_album_followed_by_compact_approval_controls(): void
    {
        $this->freezeTime();
        Storage::fake('public');
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $update = $this->update();
        $update->forceFill(['created_at' => now()->subSeconds(138)])->save();
        $researchRun = AiRun::query()->create([
            'telegram_update_id' => $update->id,
            'provider' => 'openai',
            'model' => 'gpt-5.4',
            'status' => 'completed',
            'prompt' => 'find product',
            'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 300],
            'started_at' => now(),
            'completed_at' => now(),
        ]);
        $draft = ProductDraft::query()->create([
            'telegram_update_id' => $update->id,
            'ai_run_id' => $researchRun->id,
            'requested_by_telegram_user_id' => $update->telegram_user_id,
            'title' => 'MSI Aegis Exact Black',
            'brand' => 'MSI',
            'model' => 'Aegis Exact',
            'color' => 'Black',
            'description' => 'Готовое описание товара для каталога.',
            'specifications' => [['key' => 'cpu', 'name' => 'Процессор', 'value' => 'Intel Core Ultra 9']],
            'sources' => [['title' => 'Amazon', 'url' => 'https://amazon.com/dp/EXACT', 'type' => 'marketplace']],
            'primary_source_url' => 'https://amazon.com/dp/EXACT',
            // A genuinely ready draft: specifications already reconciled
            // against this exact chosen source (ProductSpecificationReconciler)
            // - without this, DraftTelegramPresenter's own reconciliationPending()
            // check correctly treats an unset stamp as still-pending and
            // this test's "ready" expectations (caption, button layout)
            // below would never match.
            'specifications_reconciled_source_url' => 'https://amazon.com/dp/EXACT',
            'image_urls' => [],
            'images_staged_at' => now(),
            'confidence' => 0.98,
        ]);
        foreach (range(1, 3) as $position) {
            $path = "drafts/{$draft->id}/photo-{$position}.webp";
            Storage::disk('public')->put($path, "fake-image-{$position}");
            $draft->media()->create([
                'disk' => 'public',
                'path' => $path,
                'source_url' => "https://m.media-amazon.com/images/I/exact-{$position}.jpg",
                'role' => $position === 1 ? 'primary' : 'secondary',
                'mime_type' => 'image/webp',
                'checksum' => hash('sha256', "fake-image-{$position}"),
                'verification_status' => 'verified',
                'sort_order' => $position - 1,
                'is_primary' => $position === 1,
            ]);
        }
        ServerAssistantAgent::fake([[
            'response_type' => 'draft',
            'message' => 'Черновик готов.',
            'draft_id' => $draft->id,
            'product_ids' => [],
            'operation_ids' => [],
        ]]);

        (new ProcessTelegramMessage($update->id))->handle(
            app(TelegramClient::class),
            app(AiErrorPresenter::class),
        );

        Http::assertSent(function (HttpRequest $request) use ($draft): bool {
            if (! str_ends_with($request->url(), '/sendMediaGroup')) {
                return false;
            }

            $parts = collect($request->data())->keyBy('name');
            $media = json_decode((string) ($parts->get('media')['contents'] ?? ''), true) ?? [];
            $caption = (string) ($media[0]['caption'] ?? '');

            return count($media) === 3
                && str_contains($caption, "Черновик #{$draft->id} готов к добавлению")
                && str_contains($caption, '📷 Фото: 3')
                && str_contains($caption, '(~$0.0068) (2 мин 18 сек)')
                && str_contains($caption, '🔗 Источник: https://amazon.com/dp/EXACT');
        });
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) ($request['text'] ?? ''), "Итого: черновик #{$draft->id}")
            // Publishing owns the top row alone; the per-photo verbs live one
            // level down behind 🖼 Фото, and the irreversible reject sits last,
            // away from the button next to which it used to be mis-tapped.
            && data_get($request['reply_markup'] ?? [], 'inline_keyboard.0.0.callback_data') === "draft:add:{$draft->id}"
            && data_get($request['reply_markup'] ?? [], 'inline_keyboard.1.0.callback_data') === "draft:photos:{$draft->id}"
            && data_get($request['reply_markup'] ?? [], 'inline_keyboard.1.1.callback_data') === "draft:source:{$draft->id}"
            && collect(data_get($request['reply_markup'] ?? [], 'inline_keyboard', []))->last()[0]['callback_data']
                === "draft:edit:{$draft->id}"
            && collect(data_get($request['reply_markup'] ?? [], 'inline_keyboard', []))->last()[1]['callback_data']
                === "draft:reject:{$draft->id}");
    }

    public function test_a_stale_draft_id_for_an_already_approved_draft_does_not_reshow_it_as_ready(): void
    {
        // Real production bug (2026-08-05): the AI can echo a draft_id from
        // earlier in the same live conversation (its own memory of "the
        // current draft") even after that draft was already approved in a
        // prior turn - approval moves its photos onto the published product,
        // so re-showing it as "ready to add" surfaces a 0-photo draft card
        // for something that is already live in the catalog.
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $update = $this->update();
        $researchRun = AiRun::query()->create([
            'telegram_update_id' => $update->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'status' => 'completed',
            'prompt' => 'find product',
            'started_at' => now(),
            'completed_at' => now(),
        ]);
        $draft = ProductDraft::query()->create([
            'telegram_update_id' => $update->id,
            'ai_run_id' => $researchRun->id,
            'requested_by_telegram_user_id' => $update->telegram_user_id,
            'title' => 'Acer Nitro V 16 AI',
            'status' => 'approved',
            'brand' => 'Acer',
            'model' => 'Nitro V 16 AI',
            'specifications' => [],
            'sources' => [],
            'primary_source_url' => 'https://www.comfor.cz/acer',
            'image_urls' => [],
            'images_staged_at' => now(),
            'confidence' => 0.98,
        ]);
        ServerAssistantAgent::fake([[
            'response_type' => 'draft',
            'message' => 'Черновик готов.',
            'draft_id' => $draft->id,
            'product_ids' => [],
            'operation_ids' => [],
        ]]);

        (new ProcessTelegramMessage($update->id))->handle(
            app(TelegramClient::class),
            app(AiErrorPresenter::class),
        );

        Http::assertNotSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendMediaGroup'));
        Http::assertNotSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) ($request['text'] ?? ''), "Черновик #{$draft->id}"));
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && $request['text'] === 'Черновик готов.');
    }

    public function test_reply_to_text_is_prepended_as_context_for_the_agent(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $seenPrompt = null;
        ServerAssistantAgent::fake(function (string $prompt) use (&$seenPrompt): array {
            $seenPrompt = $prompt;

            return [
                'response_type' => 'answer',
                'message' => 'ок',
                'draft_id' => null,
                'product_ids' => [],
                'operation_ids' => [],
            ];
        });
        $update = TelegramUpdate::query()->create([
            'update_id' => random_int(2000, 9000),
            'telegram_user_id' => '12345',
            'chat_id' => '98765',
            'message_id' => 55,
            'text' => 'апскейль второе фото',
            'reply_to_text' => "#28 · ROG NUC (2025) Gaming Mini PC\nASUS ROG · NUC15JNK",
            'payload' => [],
            'status' => 'received',
        ]);

        (new ProcessTelegramMessage($update->id))->handle(
            app(TelegramClient::class),
            app(AiErrorPresenter::class),
        );

        $this->assertStringContainsString('ROG NUC (2025) Gaming Mini PC', (string) $seenPrompt);
        $this->assertStringContainsString('апскейль второе фото', (string) $seenPrompt);
    }

    public function test_reply_includes_a_token_usage_footnote_when_tokens_were_spent(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        ServerAssistantAgent::fake([[
            'response_type' => 'answer',
            'message' => 'Сервер работает нормально.',
            'draft_id' => null,
            'product_ids' => [],
            'operation_ids' => [],
        ]]);
        $update = $this->update();
        // Simulates a nested tool call (e.g. ResearchProduct) having already
        // spent real tokens earlier in this same Telegram interaction.
        AiRun::query()->create([
            'telegram_update_id' => $update->id,
            'provider' => 'openai',
            'model' => 'gpt-5.4',
            'status' => 'completed',
            'prompt' => 'test',
            'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 300],
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        (new ProcessTelegramMessage($update->id))->handle(
            app(TelegramClient::class),
            app(AiErrorPresenter::class),
        );

        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) $request['text'], 'Сервер работает нормально.')
            && str_contains((string) $request['text'], 'Примерно токенов потрачено: 1 200')
            && str_contains((string) $request['text'], '(~$0.0068)'));
    }

    public function test_catalog_results_are_sent_as_photo_cards(): void
    {
        Storage::fake('public');
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        [$withPhoto, $withoutPhoto] = $this->products();
        ServerAssistantAgent::fake([[
            'response_type' => 'catalog_results',
            'message' => 'Вот товары из каталога:',
            'draft_id' => null,
            'product_ids' => [$withPhoto->id, $withoutPhoto->id],
            'operation_ids' => [],
        ]]);
        $update = $this->update();

        (new ProcessTelegramMessage($update->id))->handle(
            app(TelegramClient::class),
            app(AiErrorPresenter::class),
        );

        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === '98765'
            && $request['text'] === 'Вот товары из каталога:');
        Http::assertSent(function (HttpRequest $request): bool {
            if (! str_ends_with($request->url(), '/sendPhoto')) {
                return false;
            }
            $parts = collect($request->data())->keyBy('name');
            $caption = (string) ($parts->get('caption')['contents'] ?? '');

            return $parts->get('chat_id')['contents'] === '98765'
                && str_contains($caption, 'Lenovo Card One')
                && str_contains($caption, '999 USD');
        });
        // The product without a local image falls back to a text card.
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) $request['text'], 'Lenovo Card Two'));
        $this->assertDatabaseHas('telegram_updates', ['id' => $update->id, 'status' => 'completed']);
    }

    public function test_catalog_card_sends_every_stored_photo_as_one_album(): void
    {
        Storage::fake('public');
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $category = Category::query()->where('slug', 'laptops')->firstOrFail();
        $brand = Brand::query()->firstOrCreate(['slug' => 'lenovo'], ['name' => 'Lenovo', 'is_active' => true]);
        $product = Product::query()->create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'canonical_key' => 'lenovo-gallery-test',
            'product_type' => 'laptop',
            'status' => 'published',
            'slug' => 'lenovo-gallery-test',
            'title' => 'Lenovo Gallery Test',
            'is_active' => true,
            'published_at' => now(),
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'fingerprint' => 'lenovo-gallery-test-variant',
            'name' => 'Default',
            'is_default' => true,
            'is_active' => true,
        ]);
        foreach (range(0, 2) as $index) {
            Storage::disk('public')->put("products/{$product->id}/photo-{$index}.webp", "bytes-{$index}");
            $product->media()->create([
                'product_variant_id' => $variant->id,
                'type' => 'image',
                'disk' => 'public',
                'path' => "products/{$product->id}/photo-{$index}.webp",
                'verification_status' => 'verified',
                'is_primary' => $index === 0,
                'sort_order' => $index,
            ]);
        }
        ServerAssistantAgent::fake([[
            'response_type' => 'catalog_results',
            'message' => 'Вот товар:',
            'draft_id' => null,
            'product_ids' => [$product->id],
            'operation_ids' => [],
        ]]);
        $update = $this->update();

        (new ProcessTelegramMessage($update->id))->handle(
            app(TelegramClient::class),
            app(AiErrorPresenter::class),
        );

        Http::assertSent(function (HttpRequest $request): bool {
            if (! str_ends_with($request->url(), '/sendMediaGroup')) {
                return false;
            }
            $parts = collect($request->data())->keyBy('name');
            $media = json_decode((string) ($parts->get('media')['contents'] ?? ''), true) ?? [];

            return count($media) === 3;
        });
        Http::assertNotSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendPhoto'));
    }

    public function test_catalog_card_includes_specifications_and_sources(): void
    {
        Storage::fake('public');
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $category = Category::query()->where('slug', 'laptops')->firstOrFail();
        $brand = Brand::query()->firstOrCreate(['slug' => 'lenovo'], ['name' => 'Lenovo', 'is_active' => true]);
        $product = Product::query()->create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'canonical_key' => 'lenovo-specs-test',
            'product_type' => 'laptop',
            'status' => 'published',
            'slug' => 'lenovo-specs-test',
            'title' => 'Lenovo Specs Test',
            'is_active' => true,
            'published_at' => now(),
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'fingerprint' => 'lenovo-specs-test-variant',
            'name' => 'Default',
            'is_default' => true,
            'is_active' => true,
        ]);
        $ram = AttributeDefinition::query()->firstOrCreate(
            ['key' => 'ram'],
            ['label' => 'RAM', 'data_type' => 'text', 'is_filterable' => true, 'is_variant' => true],
        );
        $variant->attributes()->create(['attribute_definition_id' => $ram->id, 'value' => '32', 'unit' => 'GB']);
        $product->sources()->create([
            'title' => 'Lenovo store', 'url' => 'https://www.lenovo.com/specs-test', 'domain' => 'lenovo.com',
            'source_type' => 'manufacturer',
        ]);
        ServerAssistantAgent::fake([[
            'response_type' => 'catalog_results',
            'message' => 'Вот товар:',
            'draft_id' => null,
            'product_ids' => [$product->id],
            'operation_ids' => [],
        ]]);
        $update = $this->update();

        (new ProcessTelegramMessage($update->id))->handle(
            app(TelegramClient::class),
            app(AiErrorPresenter::class),
        );

        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) ($request['text'] ?? ''), '💾 Оперативная память: 32 GB')
            && str_contains((string) ($request['text'] ?? ''), 'lenovo.com/specs-test'));
    }

    public function test_catalog_card_does_not_double_the_unit_when_the_value_already_spells_it_out(): void
    {
        // Real production bug (2026-08-05): the spec line always appended
        // " {$unit}" even when the value already spelled it out ("16 GB DDR5
        // (2 x 8 GB)", "180 Hz"), producing visible doubles like "180 Hz Hz".
        Storage::fake('public');
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $category = Category::query()->where('slug', 'laptops')->firstOrFail();
        $brand = Brand::query()->firstOrCreate(['slug' => 'acer'], ['name' => 'Acer', 'is_active' => true]);
        $product = Product::query()->create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'canonical_key' => 'acer-unit-double-test',
            'product_type' => 'laptop',
            'status' => 'published',
            'slug' => 'acer-unit-double-test',
            'title' => 'Acer Unit Double Test',
            'is_active' => true,
            'published_at' => now(),
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'fingerprint' => 'acer-unit-double-test-variant',
            'name' => 'Default',
            'is_default' => true,
            'is_active' => true,
        ]);
        $refreshRate = AttributeDefinition::query()->firstOrCreate(
            ['key' => 'refresh_rate'],
            ['label' => 'Частота экрана', 'data_type' => 'text', 'is_filterable' => true, 'is_variant' => true],
        );
        $variant->attributes()->create(['attribute_definition_id' => $refreshRate->id, 'value' => '180 Hz', 'unit' => 'Hz']);
        ServerAssistantAgent::fake([[
            'response_type' => 'catalog_results',
            'message' => 'Вот товар:',
            'draft_id' => null,
            'product_ids' => [$product->id],
            'operation_ids' => [],
        ]]);
        $update = $this->update();

        (new ProcessTelegramMessage($update->id))->handle(
            app(TelegramClient::class),
            app(AiErrorPresenter::class),
        );

        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) ($request['text'] ?? ''), '🔄 Частота экрана: 180 Hz')
            && ! str_contains((string) ($request['text'] ?? ''), '180 Hz Hz'));
    }

    public function test_a_duplicate_delivery_for_an_update_already_being_processed_is_discarded(): void
    {
        // A duplicate is not a job waiting its turn: the lock key is one
        // Telegram update and this is the only job that takes it, so whoever
        // holds it is already doing the exact work this delivery carries.
        // Releasing it spent the retry allowance on contention alone and then
        // failed for real - failed() would mark the live AiRun failed, close
        // the update and tell the user the attempts were exhausted while the
        // search was still running. It is discarded now: no release, no
        // handle(), no failure.
        $job = Mockery::mock(ProcessTelegramMessage::class.'[release,fail]', [7])->shouldIgnoreMissing();
        $job->shouldNotReceive('release');
        $job->shouldNotReceive('fail');
        $middleware = (new ProcessTelegramMessage(7))->middleware()[0];
        $held = Cache::lock($middleware->getLockKey($job), 60);
        $this->assertTrue($held->get());
        $handled = false;

        $middleware->handle($job, function () use (&$handled): void {
            $handled = true;
        });

        $this->assertFalse($handled);
        $this->assertNull($middleware->releaseAfter);
        $held->release();
    }

    public function test_an_uncontested_delivery_still_runs_and_frees_the_lock_afterwards(): void
    {
        $job = new ProcessTelegramMessage(8);
        $middleware = $job->middleware()[0];
        $handled = false;

        $middleware->handle($job, function () use (&$handled): void {
            $handled = true;
        });

        $this->assertTrue($handled);
        $free = Cache::lock($middleware->getLockKey($job), 60);
        $this->assertTrue($free->get(), 'The lock must be free again once the job returns.');
        $free->release();
    }

    public function test_the_overlap_lock_outlives_a_running_job_but_expires_before_its_own_retry(): void
    {
        // Both bounds are load-bearing and neither is visible from the other
        // file that sets them. Below the timeout, the lock expires under a job
        // that is still legitimately running and a duplicate starts working the
        // same update concurrently. At or above the queue's retry_after, a
        // crashed attempt's re-delivery finds its dead predecessor's lock still
        // held - and since a contested delivery is now discarded rather than
        // released, that search would vanish without a word to anyone.
        // Checked against every connection that can defer work rather than the
        // one this test run happens to use (sync, which defers nothing): the
        // bound has to hold for whichever driver production is pointed at.
        $deferring = collect(config('queue.connections'))
            ->filter(fn (array $connection): bool => is_numeric($connection['retry_after'] ?? null));

        $this->assertGreaterThanOrEqual((new ProcessTelegramMessage(9))->timeout, ProcessTelegramMessage::LOCK_SECONDS);
        $this->assertNotEmpty($deferring);

        foreach ($deferring as $name => $connection) {
            $this->assertLessThan(
                (int) $connection['retry_after'],
                ProcessTelegramMessage::LOCK_SECONDS,
                "Queue connection [{$name}] re-delivers a job before its overlap lock expires.",
            );
        }
    }

    public function test_a_retry_after_a_failure_that_finalised_itself_keeps_its_clock(): void
    {
        // attempts() > 1 alone is not the dead worker it was once read as. A
        // retry after a caught provider error is an ordinary re-delivery whose
        // predecessor did real work on this clock, and PROJECT_STRATEGY
        // reserves a fresh budget for the explicit "continue" press.
        $budget = $this->spyOnTimeBudget();
        $update = $this->update();
        AiRun::query()->create([
            'telegram_update_id' => $update->id,
            'provider' => 'openai',
            'model' => 'gpt-test',
            'status' => 'failed',
            'prompt' => 'the attempt that failed and said so',
            'started_at' => now()->subMinutes(20),
            'completed_at' => now()->subMinutes(19),
        ]);
        $budget->shouldNotReceive('restartSession');

        $this->runDelivery($update, attempts: 2);

        $this->assertDatabaseHas('telegram_updates', ['id' => $update->id, 'status' => 'completed']);
    }

    public function test_a_retry_after_a_worker_that_never_came_back_gets_a_fresh_clock(): void
    {
        // Only a process that is gone leaves its run marked running: every path
        // that ends inside handle() finalises its own, and the failed hook
        // finalises the rest.
        $budget = $this->spyOnTimeBudget();
        $update = $this->update();
        AiRun::query()->create([
            'telegram_update_id' => $update->id,
            'provider' => 'openai',
            'model' => 'gpt-test',
            'status' => 'running',
            'prompt' => 'the attempt whose process is gone',
            'started_at' => now()->subMinutes(20),
        ]);
        $budget->shouldReceive('restartSession')->once()->with($update->id);

        $this->runDelivery($update, attempts: 2);
    }

    public function test_a_second_delivery_after_the_worker_stopped_goes_on_from_the_saved_draft(): void
    {
        // Searching again from nothing paid for research twice and left a second draft.
        [$update, $run, $draft] = $this->interruptedSearch(finished: false);

        $this->deliverAgain($update);

        Queue::assertPushed(ContinueDraftGallerySearch::class, fn (ContinueDraftGallerySearch $job): bool => $job->draftId === $draft->id
            && $job->telegramUpdateId === $update->id);
        Http::assertSent(fn (HttpRequest $request): bool => str_contains((string) ($request['text'] ?? ''),
            'Обработчик остановился во время поиска. Найденное сохранено: фото — 0. Продолжаю с места остановки'));
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertSame('processing', $update->fresh()->status);
        $this->assertSame(1, ProductDraft::query()->where('telegram_update_id', $update->id)->count());
    }

    public function test_a_second_delivery_after_a_caught_failure_names_the_failure_not_a_stopped_worker(): void
    {
        [$update] = $this->interruptedSearch(finished: false);
        // The guardian finalises a gone worker's runs before requeueing; the error an attempt records is the tell.
        $update->update(['status' => 'failed', 'error' => 'Request timed out.']);
        AiRun::query()->where('telegram_update_id', $update->id)->update(['status' => 'failed']);

        $this->deliverAgain($update);

        Queue::assertPushed(ContinueDraftGallerySearch::class);
        Http::assertSent(fn (HttpRequest $request): bool => str_contains((string) ($request['text'] ?? ''), 'Поиск прервался сбоем. Найденное сохранено'));
        Http::assertNotSent(fn (HttpRequest $request): bool => str_contains((string) ($request['text'] ?? ''), 'Обработчик остановился'));
    }

    public function test_a_second_delivery_of_a_finished_card_delivers_it_instead_of_searching_again(): void
    {
        [$update] = $this->interruptedSearch(finished: true);

        $this->deliverAgain($update);

        Queue::assertNotPushed(ContinueDraftGallerySearch::class);
        Http::assertSent(fn (HttpRequest $request): bool => str_contains((string) ($request['text'] ?? ''), 'Найденное сохранено — отправляю черновик'));
        $this->assertSame(['completed', true], [$update->fresh()->status, $update->fresh()->processed_at !== null]);
    }

    /** @return array{TelegramUpdate, AiRun, ProductDraft} a request whose worker stopped after its draft was saved */
    private function interruptedSearch(bool $finished): array
    {
        Queue::fake();
        AppSetting::put('ai.max_search_cost_usd', '1');
        $budget = $this->mock(ProductSearchCostBudget::class);
        $budget->shouldReceive('unmeasurable')->andReturn(false);
        $budget->shouldReceive('hasRemaining')->andReturn(true);
        $update = $this->update();
        $update->update(['status' => 'processing', 'text' => 'Lenovo Legion 5']);
        $run = AiRun::query()->create(['telegram_update_id' => $update->id, 'provider' => 'openai', 'model' => 'gpt-test',
            'status' => 'running', 'prompt' => 'the attempt whose process is gone', 'started_at' => now()->subMinutes(9),
            'activity' => ['stage' => 'research']]);
        $draft = ProductDraft::query()->create(['telegram_update_id' => $update->id, 'ai_run_id' => $run->id,
            'requested_by_telegram_user_id' => '12345', 'title' => 'Lenovo Legion 5', 'status' => 'pending_review',
            'product_type' => 'laptop', 'primary_source_url' => 'https://shop.example/legion', 'description' => 'Verified.',
            'specifications' => [], 'sources' => [], 'image_urls' => [],
            ...($finished ? ['images_staged_at' => now(), 'gallery_status' => 'complete',
                'specifications_reconciled_source_url' => 'https://shop.example/legion'] : [])]);

        return [$update, $run, $draft];
    }

    private function deliverAgain(TelegramUpdate $update): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        ServerAssistantAgent::fake()->preventStrayPrompts();
        $job = (new ProcessTelegramMessage($update->id))->withFakeQueueInteractions();
        $job->job->attempts = 2;

        $job->handle(app(TelegramClient::class), app(AiErrorPresenter::class));
    }

    public function test_a_first_delivery_never_restarts_the_clock(): void
    {
        $budget = $this->spyOnTimeBudget();
        $update = $this->update();
        $budget->shouldNotReceive('restartSession');

        $this->runDelivery($update, attempts: 1);
    }

    private function spyOnTimeBudget(): MockInterface
    {
        return $this->partialMock(ProductSearchTimeBudget::class);
    }

    private function runDelivery(TelegramUpdate $update, int $attempts): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        ServerAssistantAgent::fake([[
            'response_type' => 'answer',
            'message' => 'Готово.',
            'draft_id' => null,
            'product_ids' => [],
            'operation_ids' => [],
        ]]);

        // The queue job the worker would hand to this delivery. attempts() is
        // the branch under test and cannot be reached any other way.
        $queueJob = Mockery::mock(QueueJob::class);
        $queueJob->shouldReceive('attempts')->andReturn($attempts);
        $queueJob->shouldReceive('getJobId')->andReturn('smoke-'.$attempts);
        $queueJob->shouldReceive('resolveName')->andReturn(ProcessTelegramMessage::class);
        $queueJob->shouldIgnoreMissing();

        $job = new ProcessTelegramMessage($update->id);
        $job->setJob($queueJob);
        $job->handle(app(TelegramClient::class), app(AiErrorPresenter::class));
    }

    public function test_failed_hook_sends_one_final_notification_after_hidden_attempts(): void
    {
        // Real production bug (2026-07-23): on the final retry attempt,
        // handle()'s catch block notifies the user and re-throws (tries
        // exhausted), then Laravel calls failed() with that same exception -
        // which used to notify a second time for the identical failure.
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        ServerAssistantAgent::fake(fn () => throw new \RuntimeException('Request timed out.'))
            ->preventStrayPrompts();
        $update = $this->update();
        $job = new ProcessTelegramMessage($update->id);

        try {
            $job->handle(app(TelegramClient::class), app(AiErrorPresenter::class));
            $this->fail('Retryable error should have been re-thrown.');
        } catch (\RuntimeException $exception) {
            $job->failed($exception);
        }

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) $request['text'], 'Автоматические попытки исчерпаны')
            && ! str_contains((string) $request['text'], 'Повторю запрос автоматически'));
    }

    public function test_failed_hook_finalizes_an_update_when_the_queue_rejects_it_before_handle_runs(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $update = $this->update();
        $update->update(['status' => 'processing', 'processed_at' => null]);
        $run = AiRun::query()->create([
            'telegram_update_id' => $update->id,
            'provider' => 'openai',
            'model' => 'gpt-test',
            'status' => 'running',
            'prompt' => 'stuck request',
            'started_at' => now(),
        ]);

        (new ProcessTelegramMessage($update->id))->failed(new \RuntimeException('Too many attempts.'));

        $this->assertSame('failed', $update->fresh()->status);
        $this->assertSame('Too many attempts.', $update->fresh()->error);
        $this->assertNotNull($update->fresh()->processed_at);
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertSame('Too many attempts.', $run->fresh()->error);
        $this->assertNotNull($run->fresh()->completed_at);
        Http::assertSentCount(1);
    }

    public function test_the_last_allowed_attempt_does_not_falsely_promise_another_automatic_retry(): void
    {
        // Real production bug (2026-08-04): tries=2, so the 2nd attempt's
        // failure is final - but handle() kept reusing the "Повторю запрос
        // автоматически" wording built for a retry that was still coming,
        // leaving the user waiting on a search that had already died.
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        ServerAssistantAgent::fake(fn () => throw new \RuntimeException('Request timed out.'))
            ->preventStrayPrompts();
        $update = $this->update();
        $job = (new ProcessTelegramMessage($update->id))->withFakeQueueInteractions();
        $job->job->attempts = 2;

        try {
            $job->handle(app(TelegramClient::class), app(AiErrorPresenter::class));
            $this->fail('Retryable error should have been re-thrown.');
        } catch (\RuntimeException) {
            // expected: handle() still rethrows so the queue's own failed-job
            // bookkeeping runs, even though no further retry actually happens.
        }

        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) $request['text'], 'Автоматические попытки исчерпаны')
            && ! str_contains((string) $request['text'], 'Повторю запрос автоматически'));
    }

    public function test_a_rate_limited_attempt_waits_for_the_providers_own_retry_after(): void
    {
        // Real production bug (2026-08-05): OpenAI's 429 body says exactly
        // when the TPM window resets ("Please try again in 20.008s."), but
        // the job retried on a blind fixed 30s backoff - firing while the
        // limit was still active (another guaranteed 429 burning a second
        // full search) or idling far longer than the provider asked for.
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $requestException = new RequestException(new HttpClientResponse(new Psr7Response(429, [], json_encode([
            'error' => [
                'message' => 'Rate limit reached for gpt-5-mini on tokens per min (TPM): '
                    .'Limit 200000, Used 199000, Requested 8000. Please try again in 20.008s.',
            ],
        ]))));
        ServerAssistantAgent::fake(fn () => throw new \RuntimeException(
            'Application rate limited by AI provider [openai].', 429, $requestException,
        ))->preventStrayPrompts();
        $update = $this->update();
        $job = (new ProcessTelegramMessage($update->id))->withFakeQueueInteractions();

        $job->handle(app(TelegramClient::class), app(AiErrorPresenter::class));

        // 20.008s from the provider, rounded up + 2s clock-skew buffer.
        $job->assertReleased(23);
        Http::assertNothingSent();
    }

    public function test_the_final_attempt_ignores_retry_after_and_fails_as_before(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $requestException = new RequestException(new HttpClientResponse(new Psr7Response(429, [], json_encode([
            'error' => ['message' => 'Rate limit reached. Please try again in 20s.'],
        ]))));
        ServerAssistantAgent::fake(fn () => throw new \RuntimeException(
            'Application rate limited by AI provider [openai].', 429, $requestException,
        ))->preventStrayPrompts();
        $update = $this->update();
        $job = (new ProcessTelegramMessage($update->id))->withFakeQueueInteractions();
        $job->job->attempts = 2;

        try {
            $job->handle(app(TelegramClient::class), app(AiErrorPresenter::class));
            $this->fail('The exhausted retryable error should still be re-thrown.');
        } catch (\RuntimeException) {
            // expected: no fourth chance is scheduled past tries=2, the
            // queue's own failed-job bookkeeping runs instead.
        }

        $job->assertNotReleased();
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) $request['text'], 'Автоматические попытки исчерпаны'));
    }

    public function test_a_retryable_error_without_a_provider_retry_after_rethrows_to_the_fixed_backoff(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        ServerAssistantAgent::fake(fn () => throw new \RuntimeException('Request timed out.'))
            ->preventStrayPrompts();
        $update = $this->update();
        $job = (new ProcessTelegramMessage($update->id))->withFakeQueueInteractions();

        try {
            $job->handle(app(TelegramClient::class), app(AiErrorPresenter::class));
            $this->fail('Retryable error without a provider retry-after should be re-thrown.');
        } catch (\RuntimeException) {
            // expected: the queue retries it on the job's fixed $backoff.
        }

        $job->assertNotReleased();
        Http::assertNothingSent();
    }

    public static function cardAssemblyStates(): array
    {
        return ['ready' => [true], 'unfinished' => [false]];
    }

    public function test_disabled_card_assembly_stops_before_buying_research_or_images(): void
    {
        app(AiSettings::class)->saveSpecificationReconciliationEnabled(false);
        ProductResearchAgent::fake()->preventStrayPrompts();
        $resolver = $this->mock(ProductImageResolver::class);
        $resolver->shouldNotReceive('resolve');
        $storage = $this->mock(ProductImageStorage::class);
        $storage->shouldNotReceive('stage');
        $update = $this->update();

        $result = json_decode((new ResearchProduct($update, $resolver, imageStorage: $storage))
            ->handle(new Request(['query' => 'Any product'])), true);

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['retryable']);
        $this->assertSame('configuration_blocked', $result['status']);
        $this->assertDatabaseCount('ai_runs', 0);
        $this->assertDatabaseCount('product_drafts', 0);
        ProductResearchAgent::assertNeverPrompted();
        $this->assertDatabaseHas('product_source_attempts', [
            'telegram_update_id' => $update->id, 'decision' => 'configuration_disabled',
        ]);
    }

    #[DataProvider('cardAssemblyStates')]
    public function test_research_tool_creates_an_audited_pending_draft(bool $ready): void
    {
        ProductResearchAgent::fake([[
            'status' => 'found',
            'title' => 'Lenovo Legion 5 16IRX9',
            'brand' => 'Lenovo',
            'model' => 'Legion 5 16IRX9',
            'category' => 'laptops',
            'product_type' => 'laptop',
            'color' => 'Luna Grey',
            'description' => 'Игровой ноутбук.',
            'specifications' => [['key' => 'ram', 'name' => 'RAM', 'value' => '32 GB']],
            'sources' => [
                ['title' => 'Amazon', 'url' => 'https://www.amazon.com/dp/LEGION', 'type' => 'marketplace'],
                ['title' => 'Lenovo', 'url' => 'https://www.lenovo.com/example', 'type' => 'manufacturer'],
            ],
            'primary_source_url' => 'https://www.amazon.com/dp/LEGION',
            'official_source_url' => 'https://www.lenovo.com/example',
            'research_notes' => null,
            'image_urls' => collect(range(1, 12))
                ->map(fn (int $index): string => "https://example.com/legion-{$index}.jpg")
                ->all(),
            'confidence' => 0.95,
            'selected_identity' => $this->observedIdentity('Legion 5 16IRX9', 'https://www.amazon.com/dp/LEGION'),
        ]]);
        $update = $this->update();

        $resolver = $this->mock(ProductImageResolver::class);
        $resolver->shouldNotReceive('resolve');
        $imageStorage = $this->mock(ProductImageStorage::class);
        $imageStorage->shouldReceive('stage')->once()->andReturnUsing(function (ProductDraft $draft) use ($ready): int {
            $draft->update([
                'images_staged_at' => now(),
                ...($ready ? [
                    'description' => 'Final description from the selected photo source.',
                    'specifications_reconciled_source_url' => $draft->primary_source_url,
                ] : ['gallery_search_stop_reason' => 'specifications_unreconciled']),
            ]);

            return 3;
        });
        $result = json_decode((new ResearchProduct($update, $resolver, imageStorage: $imageStorage))->handle(new Request([
            'query' => 'Lenovo Legion 5 32 GB',
        ])), true, flags: JSON_THROW_ON_ERROR);

        $this->assertTrue($result['ok']);
        $this->assertSame($ready ? 'found' : 'card_assembly_paused', $result['status']);
        $this->assertSame($ready, $result['ready_for_approval']);
        if ($ready) {
            $this->assertSame('Final description from the selected photo source.', $result['description']);
        } else {
            $this->assertArrayNotHasKey('description', $result);
        }
        $this->assertSame(3, $result['image_count']);
        $this->assertDatabaseHas('product_drafts', [
            'telegram_update_id' => $update->id,
            'title' => 'Lenovo Legion 5 16IRX9',
            'category' => 'laptops',
            'status' => 'pending_review',
        ]);
        $this->assertDatabaseHas('ai_operations', [
            'telegram_update_id' => $update->id,
            'action' => 'create_product_draft',
            'status' => 'completed',
        ]);
        $this->assertCount(10, ProductDraft::query()->firstOrFail()->image_urls);
    }

    public function test_research_keeps_a_zero_photo_draft_pending_when_gallery_budget_stops(): void
    {
        Queue::fake();
        ProductResearchAgent::fake([[
            'status' => 'found',
            'title' => 'Razer Blade 14 RTX 5070',
            'brand' => 'Razer',
            'model' => 'Blade 14',
            'category' => 'laptops',
            'product_type' => 'laptop',
            'color' => 'Black',
            'description' => 'Gaming laptop.',
            'specifications' => [],
            'sources' => [[
                'title' => 'PBTech',
                'url' => 'https://www.pbtech.com/product/NBKRAZ530633/model',
                'type' => 'retailer',
            ]],
            'primary_source_url' => 'https://www.pbtech.com/product/NBKRAZ530633/model',
            'official_source_url' => null,
            'research_notes' => null,
            'image_urls' => [],
            'confidence' => 0.95,
            'selected_identity' => $this->observedIdentity('Blade 14', 'https://www.pbtech.com/product/NBKRAZ530633/model'),
        ]]);
        $update = $this->update();
        $resolver = $this->mock(ProductImageResolver::class);
        $resolver->shouldNotReceive('resolve');
        $imageStorage = $this->mock(ProductImageStorage::class);
        $imageStorage->shouldReceive('stage')->once()->andReturnUsing(function (ProductDraft $draft): int {
            $draft->update([
                'images_staged_at' => now(),
                'gallery_status' => 'missing',
                'gallery_search_stop_reason' => 'cost_budget',
            ]);

            return 0;
        });

        $result = json_decode((new ResearchProduct($update, $resolver, imageStorage: $imageStorage))->handle(new Request([
            'query' => 'Razer Blade 14 RTX 5070',
        ])), true, flags: JSON_THROW_ON_ERROR);

        $draft = ProductDraft::query()->firstOrFail();

        $this->assertTrue($result['ok']);
        $this->assertSame('gallery_search_paused', $result['status']);
        $this->assertSame($draft->id, $result['draft_id']);
        $this->assertSame(0, $result['image_count']);
        $this->assertSame('pending_review', $draft->status);
        $this->assertSame('cost_budget', $draft->gallery_search_stop_reason);
        $this->assertNull($draft->reviewed_at);
        // The money/time allowance for this request is genuinely gone -
        // only an explicit user action (fresh budget) can resume it, so no
        // automatic continuation should be queued.
        Queue::assertNotPushed(ContinueDraftGallerySearch::class);
    }

    public function test_research_automatically_continues_a_zero_photo_draft_when_every_source_is_exhausted_without_a_budget_cause(): void
    {
        // Only the money/time budget is allowed to end a search for good.
        // Trying every known and AI-discovered source and finding nothing,
        // with neither limit actually hit, must stay resumable exactly like
        // a budget/time stop instead of the draft being marked "rejected"
        // with no way for the user to try again - and since the request's
        // own budget isn't spent yet, continuation is queued automatically
        // instead of waiting for the user to press a button.
        Queue::fake();
        ProductResearchAgent::fake([[
            'status' => 'found',
            'title' => 'Razer Blade 14 RTX 5070',
            'brand' => 'Razer',
            'model' => 'Blade 14',
            'category' => 'laptops',
            'product_type' => 'laptop',
            'color' => 'Black',
            'description' => 'Gaming laptop.',
            'specifications' => [],
            'sources' => [[
                'title' => 'PBTech',
                'url' => 'https://www.pbtech.com/product/NBKRAZ530633/model',
                'type' => 'retailer',
            ]],
            'primary_source_url' => 'https://www.pbtech.com/product/NBKRAZ530633/model',
            'official_source_url' => null,
            'research_notes' => null,
            'image_urls' => [],
            'confidence' => 0.95,
            'selected_identity' => $this->observedIdentity('Blade 14', 'https://www.pbtech.com/product/NBKRAZ530633/model'),
        ]]);
        $update = $this->update();
        $resolver = $this->mock(ProductImageResolver::class);
        $resolver->shouldNotReceive('resolve');
        $imageStorage = $this->mock(ProductImageStorage::class);
        $imageStorage->shouldReceive('stage')->once()->andReturnUsing(function (ProductDraft $draft): int {
            $draft->update([
                'images_staged_at' => now(),
                'gallery_status' => 'missing',
                'gallery_search_stop_reason' => 'exhausted',
            ]);

            return 0;
        });

        $result = json_decode((new ResearchProduct($update, $resolver, imageStorage: $imageStorage))->handle(new Request([
            'query' => 'Razer Blade 14 RTX 5070',
        ])), true, flags: JSON_THROW_ON_ERROR);

        $draft = ProductDraft::query()->firstOrFail();

        $this->assertTrue($result['ok']);
        $this->assertSame('gallery_search_continuing', $result['status']);
        $this->assertSame($draft->id, $result['draft_id']);
        $this->assertSame(0, $result['image_count']);
        $this->assertSame('pending_review', $draft->status);
        $this->assertSame('exhausted', $draft->gallery_search_stop_reason);
        $this->assertNull($draft->reviewed_at);
        Queue::assertPushed(
            ContinueDraftGallerySearch::class,
            fn (ContinueDraftGallerySearch $job): bool => $job->draftId === $draft->id
                && $job->chatId === (string) $update->chat_id
                && $job->telegramUpdateId === $update->id
                && $job->expectedDraftTelegramUpdateId === $update->id,
        );
    }

    public function test_research_tool_never_returns_a_clarification_question_after_web_search(): void
    {
        ProductResearchAgent::fake([[
            'status' => 'not_found',
            // Backward-compatibility guard: even a stale provider response
            // containing the removed field must not expose a question.
            'clarification_question' => 'Single module or a kit?',
            'title' => null,
            'brand' => null,
            'model' => null,
            'category' => null,
            'product_type' => null,
            'color' => null,
            'description' => null,
            'research_notes' => 'Exact requested configuration was not verified: available modules use a different form factor.',
            'specifications' => [],
            'sources' => [],
            'primary_source_url' => null,
            'official_source_url' => null,
            'image_urls' => [],
            'confidence' => 0,
        ]]);
        $update = $this->update();
        $resolver = $this->mock(ProductImageResolver::class);
        $resolver->shouldNotReceive('resolve');

        $result = json_decode((new ResearchProduct($update, $resolver))->handle(new Request([
            'query' => 'DDR4 256GB 3200MHz ECC RDIMM',
        ])), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([
            'ok' => true,
            'status' => 'not_found',
            'web_search_calls' => 0,
            'reason' => 'Exact requested configuration was not verified: available modules use a different form factor.',
        ], $result);
        $this->assertSame(0, ProductDraft::query()->count());
    }

    public function test_research_tool_discards_the_result_when_cancellation_was_requested(): void
    {
        // The cancel button can't abort the blocking AI call already in
        // flight (see TelegramProgressReporter::withCancelButton()) - it
        // only marks intent. Once that call returns, the tool must honor
        // cancel_requested_at instead of building a draft nobody asked for
        // anymore.
        ProductResearchAgent::fake([[
            'status' => 'found',
            'title' => 'Lenovo Legion 5 16IRX9',
            'brand' => 'Lenovo',
            'model' => 'Legion 5 16IRX9',
            'category' => 'laptops',
            'product_type' => 'laptop',
            'color' => 'Luna Grey',
            'description' => 'Игровой ноутбук.',
            'specifications' => [],
            'sources' => [['title' => 'Amazon', 'url' => 'https://www.amazon.com/dp/LEGION', 'type' => 'marketplace']],
            'primary_source_url' => 'https://www.amazon.com/dp/LEGION',
            'official_source_url' => null,
            'research_notes' => null,
            'image_urls' => [],
            'confidence' => 0.95,
        ]]);
        $update = $this->update();
        $update->update(['cancel_requested_at' => now()]);
        $resolver = $this->mock(ProductImageResolver::class);
        $resolver->shouldNotReceive('resolve');

        $result = json_decode((new ResearchProduct($update, $resolver))->handle(new Request([
            'query' => 'Lenovo Legion 5 32 GB',
        ])), true, flags: JSON_THROW_ON_ERROR);

        $this->assertTrue($result['ok']);
        $this->assertSame('cancelled', $result['status']);
        $this->assertSame(0, ProductDraft::query()->count());
    }

    public function test_research_agent_corrects_a_family_result_to_one_exact_configuration(): void
    {
        $base = [
            'status' => 'found',
            'title' => 'MSI Titan 18 HX AI A2XW',
            'brand' => 'MSI',
            'model' => 'Titan 18 HX AI A2XW',
            'category' => 'laptops',
            'product_type' => 'laptop',
            'color' => 'Black',
            'description' => 'Gaming laptop.',
            'official_source_url' => null,
            'research_notes' => null,
            'image_urls' => [],
            'confidence' => 0.95,
        ];
        ProductResearchAgent::fake([
            [
                ...$base,
                'specifications' => [
                    ['key' => 'sku', 'name' => 'SKU', 'value' => 'A2XW family; variants include A2XWJG and A2XWIG'],
                    ['key' => 'gpu', 'name' => 'GPU', 'value' => 'RTX 5090 or RTX 5080, varies by SKU'],
                ],
                'sources' => [[
                    'title' => 'MSI family page',
                    'url' => 'https://msi.example/titan-a2xw',
                    'type' => 'manufacturer',
                ]],
                'primary_source_url' => 'https://msi.example/titan-a2xw',
            ],
            [
                ...$base,
                'title' => 'MSI Titan 18 HX AI A2XWJG-614',
                'model' => 'A2XWJG-614',
                'specifications' => [
                    ['key' => 'sku', 'name' => 'SKU', 'value' => 'A2XWJG-614'],
                    ['key' => 'gpu', 'name' => 'GPU', 'value' => 'NVIDIA GeForce RTX 5090 24GB'],
                    ['key' => 'ram', 'name' => 'RAM', 'value' => '64GB DDR5'],
                ],
                'sources' => [[
                    'title' => 'Exact retailer offer',
                    'url' => 'https://shop.example/a2xwjg-614',
                    'type' => 'retailer',
                ]],
                'primary_source_url' => 'https://shop.example/a2xwjg-614',
            ],
        ]);
        $update = $this->update();
        $resolver = $this->mock(ProductImageResolver::class);
        $resolver->shouldNotReceive('resolve');
        $imageStorage = $this->mock(ProductImageStorage::class);
        // A real, successful stage() call reconciles specifications against
        // the chosen source before returning - it does not just hand back a
        // count. Only returning 3 here (no matching draft update) simulated
        // a run that found photos but never actually finished the card, so
        // ResearchProduct correctly reported card_assembly_paused - not a
        // bug in the gate, an unrealistic fixture that skipped what stage()
        // itself is now responsible for.
        $imageStorage->shouldReceive('stage')->once()->andReturnUsing(function (ProductDraft $draft): int {
            $draft->forceFill(['specifications_reconciled_source_url' => $draft->primary_source_url])->save();

            return 3;
        });

        $result = json_decode((new ResearchProduct($update, $resolver, imageStorage: $imageStorage))->handle(new Request([
            'query' => 'MSI Titan 18 HX AI A2XW',
        ])), true, flags: JSON_THROW_ON_ERROR);

        $draft = ProductDraft::query()->firstOrFail();
        $this->assertSame('found', $result['status']);
        $this->assertSame('A2XWJG-614', $draft->model);
        $this->assertSame('A2XWJG-614', collect($draft->specifications)->firstWhere('key', 'sku')['value']);
        $this->assertSame(2, AiRun::query()->count());
    }

    public function test_research_does_not_replace_an_exact_new_mpn_with_a_catalog_sibling(): void
    {
        $category = Category::query()->where('slug', 'components')->firstOrFail();
        $brand = Brand::query()->firstOrCreate(['slug' => 'samsung'], ['name' => 'Samsung', 'is_active' => true]);
        $existing = Product::query()->create([
            'category_id' => $category->id, 'brand_id' => $brand->id,
            'canonical_key' => ProductIdentityKey::for('Samsung', '990 PRO', 'Samsung 990 PRO 2TB'),
            'product_type' => 'component', 'status' => 'published',
            'title' => 'Samsung 990 PRO 2TB', 'model' => '990 PRO', 'is_active' => true,
        ]);
        $existing->variants()->create(['mpn' => 'MZ-V9P2T0BW', 'condition' => 'new',
            'fingerprint' => 'two-tb', 'is_default' => true, 'is_active' => true]);
        ProductResearchAgent::fake([[
            'status' => 'found', 'title' => 'Samsung 990 PRO 1TB', 'brand' => 'Samsung', 'model' => '990 PRO',
            'category' => 'components', 'product_type' => 'component', 'condition' => 'new', 'color' => 'Black',
            'description' => 'A 1TB M.2 SSD.',
            'specifications' => [
                ['key' => 'mpn', 'name' => 'MPN', 'value' => 'MZ-V9P1T0BW'],
                ['key' => 'storage', 'name' => 'Storage', 'value' => '1 TB'],
            ],
            'sources' => [['title' => 'Samsung 990 PRO 1TB MZ-V9P1T0BW', 'url' => 'https://shop.example/one-tb', 'type' => 'retailer']],
            'primary_source_url' => 'https://shop.example/one-tb', 'official_source_url' => null,
            'research_notes' => null, 'image_urls' => [], 'confidence' => 0.95,
        ]])->preventStrayPrompts();
        $update = $this->update();
        $update->update(['text' => 'Samsung 990 PRO 1TB MZ-V9P1T0BW new']);
        $images = $this->mock(ProductImageStorage::class);
        $images->shouldReceive('stage')->once()->andReturnUsing(function (ProductDraft $draft): int {
            $draft->forceFill(['specifications_reconciled_source_url' => $draft->primary_source_url])->save();

            return 3;
        });

        $result = json_decode((new ResearchProduct($update, app(ProductImageResolver::class), imageStorage: $images))
            ->handle(new Request(['query' => $update->text])), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('found', $result['status']);
        $draft = ProductDraft::query()->sole();
        $this->assertSame('MZ-V9P1T0BW', collect($draft->specifications)->firstWhere('key', 'mpn')['value']);
        $this->assertSame('Samsung 990 PRO 2TB', $existing->fresh()->title);
    }

    public function test_research_recognizes_a_product_already_in_the_catalog_instead_of_duplicating_it(): void
    {
        // Real production bug (2026-07-24): a later message about a product
        // that was already researched and approved re-triggered
        // ResearchProduct, creating a duplicate draft instead of being
        // recognized as the existing catalog entry.
        $category = Category::query()->where('slug', 'laptops')->firstOrFail();
        $brand = Brand::query()->firstOrCreate(['slug' => 'lenovo'], ['name' => 'Lenovo', 'is_active' => true]);
        $existing = Product::query()->create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'canonical_key' => ProductIdentityKey::for('Lenovo', 'Legion 5 16IRX9', 'Lenovo Legion 5 16IRX9'),
            'product_type' => 'laptop',
            'status' => 'published',
            'slug' => 'lenovo-legion-5-16irx9',
            'title' => 'Lenovo Legion 5 16IRX9',
            'is_active' => true,
            'published_at' => now(),
        ]);
        ProductResearchAgent::fake([[
            'status' => 'found',
            'title' => 'Lenovo Legion 5 16IRX9',
            'brand' => 'Lenovo',
            'model' => 'Legion 5 16IRX9',
            'category' => 'laptops',
            'product_type' => 'laptop',
            'color' => 'Luna Grey',
            'description' => 'Игровой ноутбук.',
            'specifications' => [['key' => 'ram', 'name' => 'RAM', 'value' => '32 GB']],
            'sources' => [
                ['title' => 'Amazon', 'url' => 'https://www.amazon.com/dp/LEGION', 'type' => 'marketplace'],
                ['title' => 'Lenovo', 'url' => 'https://www.lenovo.com/example', 'type' => 'manufacturer'],
            ],
            'primary_source_url' => 'https://www.amazon.com/dp/LEGION',
            'official_source_url' => 'https://www.lenovo.com/example',
            'research_notes' => null,
            'image_urls' => [],
            'confidence' => 0.95,
            'selected_identity' => $this->observedIdentity('Legion 5 16IRX9', 'https://www.amazon.com/dp/LEGION'),
        ]]);
        $update = $this->update();
        $resolver = $this->mock(ProductImageResolver::class);
        $resolver->shouldNotReceive('resolve');

        $result = json_decode((new ResearchProduct($update, $resolver))->handle(new Request([
            'query' => 'Lenovo Legion 5 32 GB',
        ])), true, flags: JSON_THROW_ON_ERROR);

        $this->assertTrue($result['ok']);
        $this->assertSame('already_in_catalog', $result['status']);
        $this->assertSame($existing->id, $result['product_id']);
        $this->assertSame(0, ProductDraft::query()->count());
        // It has no price: on sale, and the site does not show it - the answer says so, not «it is on the site»
        // (decision of 2026-12-19).
        $this->assertSame([true, false, Product::NO_PRICE], [$result['on_sale'], $result['shown_on_site'], $result['not_shown_reason']]);
    }

    public function test_research_sends_the_real_catalog_card_when_it_recognizes_an_existing_product(): void
    {
        // A free-text "you already have this" from the AI is a worse answer
        // than just showing the real, current card - especially since the
        // AI can't be trusted to always phrase it, or to attach the photo.
        // This must not depend on the AI's wording at all.
        Storage::fake('public');
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $category = Category::query()->where('slug', 'laptops')->firstOrFail();
        $brand = Brand::query()->firstOrCreate(['slug' => 'lenovo'], ['name' => 'Lenovo', 'is_active' => true]);
        $existing = Product::query()->create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'canonical_key' => ProductIdentityKey::for('Lenovo', 'Legion 5 16IRX9', 'Lenovo Legion 5 16IRX9'),
            'product_type' => 'laptop',
            'status' => 'published',
            'slug' => 'lenovo-legion-5-16irx9',
            'title' => 'Lenovo Legion 5 16IRX9',
            'is_active' => true,
            'published_at' => now(),
        ]);
        $path = "products/{$existing->id}/photo.webp";
        Storage::disk('public')->put($path, 'fake-image');
        $existing->media()->create([
            'type' => 'image',
            'disk' => 'public',
            'path' => $path,
            'source_url' => 'https://example.com/legion.jpg',
            'verification_status' => 'verified',
            'is_primary' => true,
            'sort_order' => 0,
        ]);
        ProductResearchAgent::fake([[
            'status' => 'found',
            'title' => 'Lenovo Legion 5 16IRX9',
            'brand' => 'Lenovo',
            'model' => 'Legion 5 16IRX9',
            'category' => 'laptops',
            'product_type' => 'laptop',
            'color' => 'Luna Grey',
            'description' => 'Игровой ноутбук.',
            'specifications' => [],
            'sources' => [['title' => 'Amazon', 'url' => 'https://www.amazon.com/dp/LEGION', 'type' => 'marketplace']],
            'primary_source_url' => 'https://www.amazon.com/dp/LEGION',
            'official_source_url' => null,
            'research_notes' => null,
            'image_urls' => [],
            'confidence' => 0.95,
            'selected_identity' => $this->observedIdentity('Legion 5 16IRX9', 'https://www.amazon.com/dp/LEGION'),
        ]]);
        $update = $this->update();
        $resolver = $this->mock(ProductImageResolver::class);
        $resolver->shouldNotReceive('resolve');

        json_decode((new ResearchProduct($update, $resolver))->handle(new Request([
            'query' => 'Lenovo Legion 5 32 GB',
        ])), true, flags: JSON_THROW_ON_ERROR);

        // A single attached photo goes out via /sendPhoto (TelegramClient
        // only uses /sendMediaGroup for 2+ images), with a plain caption field.
        Http::assertSent(function (HttpRequest $request) use ($existing): bool {
            if (! str_ends_with($request->url(), '/sendPhoto')) {
                return false;
            }

            $caption = (string) collect($request->data())->firstWhere('name', 'caption')['contents'];

            return str_contains($caption, '✅ Такой товар уже есть в каталоге')
                && str_contains($caption, "#{$existing->id} · {$existing->title}");
        });
    }

    public function test_a_repeat_of_a_sleeping_product_shows_its_card_with_the_button_that_wakes_it(): void
    {
        // Operator's decision, 2026-11-11. The same product comes in again while
        // its card is off sale: no second card, the old one with the way back.
        Storage::fake('public');
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        $brand = Brand::query()->firstOrCreate(['slug' => 'lenovo'], ['name' => 'Lenovo', 'is_active' => true]);
        $sleeping = Product::query()->create([
            'category_id' => Category::query()->where('slug', 'laptops')->value('id'), 'brand_id' => $brand->id,
            'canonical_key' => ProductIdentityKey::for('Lenovo', 'Legion 5 16IRX9', 'Lenovo Legion 5 16IRX9'),
            'product_type' => 'laptop', 'status' => 'published', 'slug' => 'lenovo-legion-5-16irx9',
            'title' => 'Lenovo Legion 5 16IRX9', 'is_active' => false, 'published_at' => now(),
        ]);
        ProductResearchAgent::fake([[
            'status' => 'found', 'title' => 'Lenovo Legion 5 16IRX9', 'brand' => 'Lenovo', 'model' => 'Legion 5 16IRX9',
            'category' => 'laptops', 'product_type' => 'laptop', 'color' => 'Luna Grey', 'description' => 'Игровой ноутбук.',
            'specifications' => [], 'sources' => [['title' => 'Amazon', 'url' => 'https://www.amazon.com/dp/LEGION', 'type' => 'marketplace']],
            'primary_source_url' => 'https://www.amazon.com/dp/LEGION', 'official_source_url' => null, 'research_notes' => null,
            'image_urls' => [], 'confidence' => 0.95,
            'selected_identity' => $this->observedIdentity('Legion 5 16IRX9', 'https://www.amazon.com/dp/LEGION'),
        ]]);
        $resolver = $this->mock(ProductImageResolver::class);
        $resolver->shouldNotReceive('resolve');

        $result = json_decode((new ResearchProduct($this->update(), $resolver))->handle(new Request([
            'query' => 'Lenovo Legion 5 32 GB',
        ])), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['already_in_catalog', $sleeping->id, false], [$result['status'], $result['product_id'], $result['on_sale']]);
        $this->assertSame(0, ProductDraft::query()->count());
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) $request['text'], '💤 Такой товар уже есть в каталоге: он снят с продажи')
            && str_contains((string) $request['text'], '💤 Снят с продажи')
            && collect(data_get($request->data(), 'reply_markup.inline_keyboard', []))->flatten(1)->pluck('callback_data')
                ->contains("product:wake:{$sleeping->id}"));
    }

    /** @return array{Product, Product} */
    private function products(): array
    {
        $category = Category::query()->where('slug', 'laptops')->firstOrFail();
        $brand = Brand::query()->firstOrCreate(['slug' => 'lenovo'], ['name' => 'Lenovo', 'is_active' => true]);
        $make = function (string $slug, string $title, ?float $price) use ($category, $brand): array {
            $product = Product::query()->create([
                'category_id' => $category->id,
                'brand_id' => $brand->id,
                'canonical_key' => $slug,
                'product_type' => 'laptop',
                'status' => 'published',
                'slug' => $slug,
                'title' => $title,
                'is_active' => true,
                'published_at' => now(),
            ]);
            $variant = ProductVariant::query()->create([
                'product_id' => $product->id,
                'fingerprint' => $slug.'-variant',
                'name' => 'Default',
                'price' => $price,
                'currency' => 'USD',
                'stock_status' => 'in_stock',
                'is_default' => true,
                'is_active' => true,
            ]);

            return [$product, $variant];
        };
        [$withPhoto, $variantOne] = $make('lenovo-card-one', 'Lenovo Card One', 999);
        [$withoutPhoto] = $make('lenovo-card-two', 'Lenovo Card Two', 499);

        Storage::disk('public')->put("products/{$withPhoto->id}/primary-test.webp", 'fake-image-bytes');
        $withPhoto->media()->create([
            'product_variant_id' => $variantOne->id,
            'type' => 'image',
            'disk' => 'public',
            'path' => "products/{$withPhoto->id}/primary-test.webp",
            'url' => "/storage/products/{$withPhoto->id}/primary-test.webp",
            'verification_status' => 'verified',
            'is_primary' => true,
            'sort_order' => 0,
        ]);

        return [$withPhoto, $withoutPhoto];
    }

    private function update(): TelegramUpdate
    {
        return TelegramUpdate::query()->create([
            'update_id' => random_int(2000, 9000),
            'telegram_user_id' => '12345',
            'chat_id' => '98765',
            'message_id' => 55,
            'text' => 'Проверь состояние сервера',
            'payload' => ['update_id' => 2001],
            'status' => 'received',
        ]);
    }
}
