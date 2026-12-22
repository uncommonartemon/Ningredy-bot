<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Agents\TelegramDraftEditAgent;
use App\Ai\Agents\TelegramProductUploadAgent;
use App\Models\AiRun;
use App\Models\ProductDraft;
use App\Models\TelegramUpdate;
use App\Services\Catalog\ShopCurrency;
use App\Services\Telegram\DraftTelegramPresenter;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramDraftEditor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** One shop, one currency: a price said in crowns is taken as said (decision of 2026-12-22). */
class ShopCurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    }

    #[DataProvider('prices')]
    public function test_a_price_in_the_shops_own_words_is_taken_without_a_model(string $words, string $amount, ?string $currency): void
    {
        [$draft, $message] = $this->draft();
        TelegramDraftEditAgent::fake()->preventStrayPrompts();
        $editor = app(TelegramDraftEditor::class);

        $commercial = $editor->apply($draft, $message, $editor->propose($draft, $message, $words))->manualIntake()['commercial'];

        TelegramDraftEditAgent::assertNeverPrompted();
        $this->assertSame($amount, $commercial['price_amount']);
        $this->assertSame($currency, $commercial['currency'] ?? null);
    }

    public static function prices(): array
    {
        return [
            'crowns in Russian' => ['цена 6500 крон', '6500.00', 'CZK'],
            'crowns in short' => ['Цена: 12 500 кч', '12500.00', 'CZK'],
            'crowns as they are written here' => ['цена 900 Kč', '900.00', 'CZK'],
            'a code' => ['цена: 350,50 eur', '350.50', 'EUR'],
            'no currency' => ['цена 900', '900.00', null],
        ];
    }

    public function test_a_word_that_is_not_a_currency_goes_to_the_model_as_the_person_wrote_it(): void
    {
        [$draft, $message] = $this->draft();
        TelegramDraftEditAgent::fake(function (string $prompt): array {
            $this->assertStringContainsString('цена 11 тысяч', $prompt);

            return ['summary' => 'Цена.', 'changes' => [['field' => 'price_amount', 'name' => null, 'value' => '11000', 'evidence_quote' => 'цена 11 тысяч']]];
        })->preventStrayPrompts();

        app(TelegramDraftEditor::class)->propose($draft, $message, 'цена 11 тысяч');

        TelegramDraftEditAgent::assertPrompted(fn (): bool => true);
    }

    public function test_every_agent_that_reads_money_knows_the_currency_of_the_shop(): void
    {
        $update = $this->update();
        foreach ([new ServerAssistantAgent($update), new TelegramDraftEditAgent, new TelegramProductUploadAgent] as $agent) {
            $instructions = (string) $agent->instructions();

            $this->assertStringContainsString(ShopCurrency::RULE, $instructions, $agent::class);
            $this->assertStringNotContainsString('CURRENCY_RULE', $instructions, $agent::class);
        }
    }

    public function test_the_card_says_the_shops_currency_beside_a_price_named_without_one(): void
    {
        [$draft, $message] = $this->draft();
        $editor = app(TelegramDraftEditor::class);
        $draft = $editor->apply($draft, $message, $editor->propose($draft, $message, 'цена 900'));

        app(DraftTelegramPresenter::class)->sendReview(app(TelegramClient::class), 'chat-1', $draft);

        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['text'] ?? ''), 'цена 900.00 CZK'));
    }

    /** @return array{0: ProductDraft, 1: TelegramUpdate} a found product and a message about it */
    private function draft(): array
    {
        $origin = $this->update();
        $run = AiRun::query()->create(['telegram_update_id' => $origin->id, 'provider' => 'local', 'model' => 'fixture', 'status' => 'completed',
            'prompt' => 'fixture', 'started_at' => now(), 'completed_at' => now()]);
        $draft = ProductDraft::query()->create(['telegram_update_id' => $origin->id, 'ai_run_id' => $run->id, 'requested_by_telegram_user_id' => 'user-1',
            'status' => 'pending_review', 'title' => 'Test laptop', 'model' => 'Test 14', 'condition' => 'new', 'category' => 'laptops', 'product_type' => 'laptop',
            'primary_source_url' => 'https://shop.example/product', 'specifications_reconciled_source_url' => 'https://shop.example/product',
            'images_staged_at' => now(), 'specifications' => [], 'sources' => [], 'image_urls' => []]);

        return [$draft, $this->update()];
    }

    private function update(): TelegramUpdate
    {
        return TelegramUpdate::query()->create(['update_id' => random_int(1000, 999_999), 'chat_id' => 'chat-1', 'telegram_user_id' => 'user-1',
            'status' => 'completed', 'payload' => []]);
    }
}
