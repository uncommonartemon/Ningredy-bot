<?php

namespace Tests\Feature;

use App\Ai\Agents\CatalogTranslationAgent;
use App\Ai\Agents\ProductSpecificationReconciliationAgent;
use App\Filament\Pages\CatalogLanguagesPage;
use App\Jobs\TranslateProductText;
use App\Models\AiRun;
use App\Models\AttributeDefinition;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\ProductVariant;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\BotHealth;
use App\Services\Products\CatalogLocales;
use App\Services\Products\CatalogTextTranslator;
use App\Services\Telegram\DraftTelegramPresenter;
use App\Services\Telegram\TelegramClient;
use Database\Seeders\StarterCatalogSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Operator, 2026-11-01: the shop speaks Czech and Ukrainian; English is the text the
 * bot reads on the web and checks facts against, kept as the source, not shown.
 */
class CatalogLanguagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_czech_and_ukrainian_are_made_and_shown_unless_the_admin_says_otherwise(): void
    {
        $this->assertSame(['cs' => 'Čeština', 'uk' => 'Українська'], CatalogLocales::contentTranslations());
        $this->assertSame(['cs', 'uk'], CatalogLocales::storefrontLocales());
        // The operator reads Russian; of the languages made, Ukrainian is the closest.
        $this->assertSame('uk', CatalogLocales::telegramCardLocale());

        CatalogLocales::save(['cs', 'ru'], ['uk', 'en'], 'ru');

        // A storefront language is always translated into (decision of 2026-11-27), ticked or not.
        $this->assertSame(['cs' => 'Čeština', 'uk' => 'Українська', 'ru' => 'Русский'], CatalogLocales::contentTranslations());
        $this->assertSame(['uk', 'en'], CatalogLocales::storefrontLocales());
        $this->assertSame('ru', CatalogLocales::telegramCardLocale());

        // A Telegram language the bot no longer makes falls back to one it does.
        CatalogLocales::save(['cs'], ['cs'], 'ru');
        $this->assertSame('cs', CatalogLocales::telegramCardLocale());
        // No translation at all, with only the English storefront: the card stays in its English source.
        CatalogLocales::save([], ['en'], 'cs');
        $this->assertSame([], CatalogLocales::contentTranslations());
        $this->assertSame('en', CatalogLocales::telegramCardLocale());
    }

    public function test_the_card_assembly_translates_into_every_enabled_language(): void
    {
        $agent = app(ProductSpecificationReconciliationAgent::class);
        $schema = $agent->schema(new JsonSchemaTypeFactory);

        $this->assertSame(['cs', 'uk'], array_keys($schema['translations']->toArray()['properties']));
        $this->assertStringContainsString('translations.cs (Čeština), translations.uk (Українська)', (string) $agent->instructions());

        CatalogLocales::save(['uk'], ['uk'], 'uk');
        $this->assertSame(['uk'], array_keys(app(ProductSpecificationReconciliationAgent::class)->schema(new JsonSchemaTypeFactory)['translations']->toArray()['properties']));
    }

    public function test_the_telegram_card_shows_the_description_in_the_chosen_language(): void
    {
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 71]]));
        $draft = $this->draft(['cs' => ['title' => 'Notebook', 'description' => 'Ověřený popis.'],
            'uk' => ['title' => 'Ноутбук', 'description' => 'Перевірений опис.']]);

        app(DraftTelegramPresenter::class)->sendControls(app(TelegramClient::class), '98765', $draft);
        CatalogLocales::save(['cs', 'uk'], ['cs', 'uk'], 'en');
        app(DraftTelegramPresenter::class)->sendControls(app(TelegramClient::class), '98765', $draft->fresh());

        Http::assertSent(fn (Request $request): bool => str_contains((string) $request['text'], 'Перевірений опис.'));
        Http::assertSent(fn (Request $request): bool => str_contains((string) $request['text'], 'Verified English description.'));
    }

    public function test_the_telegram_card_itself_is_in_the_chosen_language(): void
    {
        // Operator's decision, 2026-11-01. The card with its
        // title, description and characteristics, not only the summary under it.
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 72]]));
        $draft = $this->draft(['uk' => ['title' => 'Ноутбук Lenovo ThinkPad E14', 'description' => 'Перевірений опис.',
            'specifications' => [['key' => 'cpu', 'name' => 'Процесор', 'value' => 'Intel Core i5-1335U']]]],
            [['key' => 'cpu', 'name' => 'Processor', 'value' => 'Intel Core i5-1335U',
                'source_url' => 'https://shop.example/e14', 'source_excerpt' => 'Intel Core i5-1335U']]);

        app(DraftTelegramPresenter::class)->sendReview(app(TelegramClient::class), '98765', $draft->fresh());

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) $request['text'], '🏷 Ноутбук Lenovo ThinkPad E14')
            && str_contains((string) $request['text'], 'Перевірений опис.')
            && str_contains((string) $request['text'], 'Процесор: Intel Core i5-1335U'));
    }

    public function test_the_storefront_receives_its_languages(): void
    {
        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('catalogLocales.storefront', ['cs', 'uk'])
            ->where('catalogLocales.content', ['cs', 'uk'])
            ->etc());
    }

    public function test_the_default_configuration_is_named_by_the_shop_not_by_its_stored_russian_name(): void
    {
        $product = $this->product();

        $this->get(route('products.show', $product))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('product.variants.0.is_base_configuration', true)
            ->etc());
    }

    public function test_missing_translations_are_filled_and_existing_ones_are_kept(): void
    {
        $product = $this->product();
        $requests = [];
        CatalogTranslationAgent::fake(function (string $prompt) use (&$requests): array {
            $requests[] = json_decode($prompt, true);
            $translations = [];
            foreach (end($requests)['items'] as $item) {
                foreach ($item['locales'] as $locale) {
                    // A name typed in Russian is answered in the language's own script.
                    $text = $locale !== 'uk' && preg_match('/\p{Cyrillic}/u', $item['text']) === 1 ? $item['id'] : $item['text'];
                    $translations[] = ['locale' => $locale, 'id' => $item['id'], 'text' => strtoupper($locale).': '.$text];
                }
            }

            return ['translations' => $translations];
        })->preventStrayPrompts();

        $filled = app(CatalogTextTranslator::class)->translate($product);

        $product->refresh();
        // The Czech title written by hand stays; what was missing is filled.
        $this->assertSame('Ruční název', $product->translations['cs']['title']);
        $this->assertSame('CS: Fast laptop for work.', $product->translations['cs']['description']);
        $this->assertSame('UK: Lenovo ThinkPad E14 laptop', $product->translations['uk']['title']);
        $value = $product->attributes()->with('definition')->where('value', 'Intel Core i5')->sole();
        $this->assertSame('UK: Intel Core i5', $value->translations['uk']);
        // Codes and numbers are not sent: "16 GB" reads the same everywhere.
        $ids = array_column($requests[0]['items'], 'id');
        $this->assertNotContains('value.'.$product->attributes()->where('value', '16 GB')->value('id'), $ids);
        $this->assertGreaterThan(0, $filled);
        $this->assertDatabaseHas('ai_runs', ['status' => 'completed']);
        // A characteristic's name is shared by every product: it is not asked once per card but by
        // the names' request for the whole catalog, which the card's job makes at once.
        $this->assertNotContains('label.'.$value->attribute_definition_id, $ids);
        (new TranslateProductText($product->id))->handle(app(CatalogTextTranslator::class));
        $this->assertSame('UK: Processor', $value->definition->fresh()->translations['uk']);
        $this->assertCount(2, $requests);

        // Live 2026-11-01: a variant's translations are the product's text for that variant, never a
        // translation of its configuration name (every Ukrainian card read «Базова конфігурація»).
        $variant = $product->variants()->sole();
        $this->assertSame('UK: Lenovo ThinkPad E14 laptop', $variant->translations['uk']['title']);
        $this->assertSame('Ruční název', $variant->translations['cs']['title']);
        $this->assertSame('CS: Fast laptop for work.', $variant->translations['cs']['description']);
        $this->assertNotContains('variant.'.$variant->id.'.title', $ids);

        // Nothing is missing any more: no further paid call.
        $this->assertSame([], app(CatalogTextTranslator::class)->pendingProductIds());
        $this->assertSame(0, app(CatalogTextTranslator::class)->translate($product->fresh()));
        $this->assertCount(2, $requests);
    }

    /**
     * Fourteen searched cards stood untranslated, most at the ends of evening sessions: a
     * translation was made only when something asked for it, one failed or interrupted
     * request was the only one, and nothing said so. The scheduler asks again, the same
     * texts not more than once in six hours, and the status page names the cards.
     */
    public function test_a_translation_that_failed_is_asked_again_by_the_scheduler_after_a_wait(): void
    {
        $product = $this->product();
        CatalogTranslationAgent::fake(fn () => throw new \RuntimeException('provider timeout'))->preventStrayPrompts();
        (new TranslateProductText($product->id))->handle(app(CatalogTextTranslator::class));
        $this->assertDatabaseHas('ai_runs', ['status' => 'failed']);
        $health = collect(app(BotHealth::class)->checks())->firstWhere('key', 'translations');
        $this->assertSame('down', $health['state']);
        $this->assertStringContainsString('#'.$product->id, $health['detail']);

        Queue::fake();
        // The same texts are not asked again every ten minutes ...
        $this->artisan('catalog:translate-missing --due')->assertSuccessful();
        Queue::assertNotPushed(TranslateProductText::class);
        // ... but after the wait they are, by the catch-up the scheduler runs.
        $this->travel(6)->hours();
        $this->travel(1)->minutes();
        $this->artisan('catalog:translate-missing --due')->assertSuccessful();
        Queue::assertPushed(TranslateProductText::class, fn (TranslateProductText $job): bool => $job->productId === $product->id && $job->onlyIfDue);
        $this->assertTrue(collect(app(Schedule::class)->events())->contains(fn ($event): bool => str_contains((string) $event->command, 'catalog:translate-missing --due')));
    }

    public function test_a_queued_catch_up_is_skipped_when_the_same_texts_were_asked_meanwhile_and_new_texts_are_asked_at_once(): void
    {
        $product = $this->product();
        $asked = 0;
        CatalogTranslationAgent::fake(function (string $prompt) use (&$asked): array {
            // The card's own texts; the names beside them are the names' request, with its own wait.
            $asked += (int) str_contains($prompt, '"product.title"');

            // The model leaves everything unfilled.
            return ['translations' => []];
        })->preventStrayPrompts();
        $translator = app(CatalogTextTranslator::class);

        (new TranslateProductText($product->id, onlyIfDue: true))->handle($translator);
        // A second copy queued behind a long search: nothing new to ask.
        (new TranslateProductText($product->id, onlyIfDue: true))->handle($translator);
        $this->assertSame(1, $asked);
        $this->assertSame([], $translator->dueProductIds());
        $this->assertSame([$product->id], $translator->pendingProductIds());

        // A new title is new text: asked at once.
        $product->update(['title' => 'Lenovo ThinkPad E14 Gen 6 laptop']);
        $this->assertSame([$product->id], $translator->dueProductIds());
        // The admin's button and a request from the chat always ask.
        (new TranslateProductText($product->id))->handle($translator);
        (new TranslateProductText($product->id))->handle($translator);
        $this->assertSame(3, $asked);
    }

    public function test_the_admin_page_saves_the_languages_and_queues_the_missing_translations(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Queue::fake();
        $product = $this->product();

        Livewire::test(CatalogLanguagesPage::class)
            ->set('data.translations', ['cs', 'ru'])->set('data.storefront', ['cs', 'en'])->set('data.telegram_card', 'ru')
            ->call('save')->assertHasNoErrors();
        $this->assertSame(['cs' => 'Čeština', 'ru' => 'Русский'], CatalogLocales::contentTranslations());
        $this->assertSame(['cs', 'en'], CatalogLocales::storefrontLocales());

        Livewire::test(CatalogLanguagesPage::class)->callAction('translateMissing');
        Queue::assertPushed(TranslateProductText::class, fn (TranslateProductText $job): bool => $job->productId === $product->id);
    }

    public function test_the_starter_categories_carry_their_names_in_the_shop_languages(): void
    {
        app(StarterCatalogSeeder::class)->run();

        $laptops = Category::query()->where('slug', 'laptops')->sole();
        $this->assertSame(['cs' => 'Notebooky', 'en' => 'Laptops', 'uk' => 'Ноутбуки'],
            $laptops->translations()->orderBy('locale')->pluck('name', 'locale')->all());
    }

    private function product(): Product
    {
        $category = Category::query()->where('slug', 'laptops')->firstOrFail();
        $product = Product::query()->create(['category_id' => $category->id, 'title' => 'Lenovo ThinkPad E14 laptop',
            'slug' => 'lenovo-thinkpad-e14', 'description' => 'Fast laptop for work.', 'status' => 'published', 'is_active' => true,
            'translations' => ['cs' => ['title' => 'Ruční název']]]);
        $cpu = AttributeDefinition::query()->where('key', 'cpu')->firstOrFail();
        // A definition keeps its English name among its translations; its label may be Russian.
        $cpu->update(['translations' => ['en' => 'Processor']]);
        $ram = AttributeDefinition::query()->where('key', 'ram')->firstOrFail();
        $product->attributes()->create(['attribute_definition_id' => $cpu->id, 'value' => 'Intel Core i5', 'normalized_value' => 'intel core i5']);
        $product->attributes()->create(['attribute_definition_id' => $ram->id, 'value' => '16 GB', 'normalized_value' => '16 gb']);
        // The draft workflow gives a card's only configuration this name and the card's own translations.
        $product->variants()->create(['quantity' => 1, 'name' => ProductVariant::DEFAULT_NAME, 'price' => 18990, 'currency' => 'CZK', 'is_default' => true, 'is_active' => true,
            'translations' => ['cs' => ['title' => 'Ruční název']]]);

        return $product;
    }

    private function draft(array $translations, array $specifications = []): ProductDraft
    {
        $update = TelegramUpdate::create(['update_id' => 910315, 'chat_id' => '98765', 'telegram_user_id' => '12345',
            'text' => 'Lenovo ThinkPad E14', 'payload' => [], 'status' => 'received']);
        $run = AiRun::create(['telegram_update_id' => $update->id, 'provider' => 'local', 'model' => 'fixture', 'status' => 'completed',
            'prompt' => 'Fixture', 'started_at' => now(), 'completed_at' => now()]);

        return ProductDraft::create(['telegram_update_id' => $update->id, 'ai_run_id' => $run->id,
            'requested_by_telegram_user_id' => '12345', 'title' => 'Lenovo ThinkPad E14', 'brand' => 'Lenovo', 'model' => 'ThinkPad E14',
            'description' => 'Verified English description.', 'translations' => $translations,
            'status' => 'pending_review', 'category' => 'laptops', 'product_type' => 'laptop', 'condition' => 'new',
            'specifications' => $specifications, 'sources' => [['url' => 'https://shop.example/e14', 'title' => 'E14']], 'image_urls' => [],
            'primary_source_url' => 'https://shop.example/e14', 'specifications_reconciled_source_url' => 'https://shop.example/e14',
            'gallery_status' => 'complete', 'images_staged_at' => now()]);
    }
}
