<?php

namespace Tests\Feature;

use App\Ai\Agents\ProductResearchAgent;
use App\Ai\Tools\ResearchProduct;
use App\Models\AiRun;
use App\Models\ProductDraft;
use App\Models\TelegramUpdate;
use App\Services\Products\ProductImageResolver;
use App\Services\Products\ProductImageStorage;
use App\Services\Products\ProductRequestContext;
use App\Services\Products\ProductResearchConfigurationGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

/**
 * Live #962: a barcode was typed after a question about another card. The code databases named its product at once, the
 * research built the card of the other one, and the barcode was called a mismatch. The barcode's product was found the next
 * hour, by its name.
 */
class TypedBarcodeDecidesTest extends TestCase
{
    use RefreshDatabase;

    private const string TYPED = '4719331355494';

    private const string OTHER = '4719331355722';

    public function test_an_answer_about_another_product_than_the_typed_barcodes_is_sent_back_with_the_products_name(): void
    {
        $entry = $this->judge($this->answer('RTX 5070', self::OTHER));

        $this->assertNotNull($entry);
        $this->assertStringContainsString('typed the barcode '.self::TYPED, ProductResearchConfigurationGuard::barcodeQuestion($entry));
        $this->assertStringContainsString('GeForce RTX 5080', ProductResearchConfigurationGuard::barcodeQuestion($entry));
        // The agent said itself that it did not use the entry, and gave no barcode at all.
        $this->assertNotNull($this->judge(['code_lookup_verdict' => ['decision' => 'ignored', 'reason' => 'It is an RTX 5080.']] + $this->answer('RTX 5070', null)));
    }

    public function test_answers_that_agree_with_the_barcode_or_say_why_not_are_taken(): void
    {
        $this->assertNull($this->judge($this->answer('RTX 5080', self::TYPED)), 'the product of the barcode');
        $this->assertNull($this->judge($this->answer('RTX 5080', '0889523041185'), entry: ['gtins' => [self::TYPED, '889523041185']]), 'another barcode of the same product');
        $this->assertNull($this->judge($this->answer('RTX 5080', null)), 'no barcode in the answer and no quarrel with the entry');
        $this->assertNull($this->judge($this->answer('RTX 5070', self::OTHER), typed: self::TYPED.' + '.self::OTHER, more: [['source' => 'icecat',
            'code' => self::OTHER, 'title' => 'RTX 5070', 'gtins' => []]]), 'two barcodes in one message: the product of either');
        $this->assertNull($this->judge(['unconfirmed_operator_codes' => [self::TYPED]] + $this->answer('RTX 5070', self::OTHER)), 'the entry is wrong, and the operator is told');
        $this->assertNull($this->judge($this->answer('RTX 5070', self::OTHER), typed: ''), 'the barcode was read from a photograph, where a digit can be misread');
        $this->assertNull($this->judge($this->answer('RTX 5070', self::OTHER), entry: ['code' => 'GIGABYTE GV-N5080', 'gtins' => []]), 'an entry found by another code');
        $this->assertNull(app(ProductResearchConfigurationGuard::class)->barcodeConflict($this->answer('RTX 5070', self::OTHER), [], self::TYPED), 'nobody knows the barcode');
    }

    public function test_the_research_is_asked_once_more_and_the_card_is_the_barcodes_product(): void
    {
        $this->research($this->answer('RTX 5070', self::OTHER), ['request_differences' => [['requirement' => 'model', 'requested' => 'RTX 5070', 'found' => 'RTX 5080',
            'evidence' => 'The barcode is on the page of the RTX 5080.']]] + $this->answer('RTX 5080', self::TYPED));

        $this->assertSame('GIGABYTE GeForce RTX 5080 GAMING OC', ProductDraft::query()->sole()->title);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'openai')
            && str_contains((string) json_encode($request->data()), 'The operator typed the barcode '.self::TYPED));
    }

    public function test_an_agent_that_keeps_its_product_is_asked_once_and_the_card_says_whose_barcode_it_is(): void
    {
        $this->research($this->answer('RTX 5070', self::OTHER), ['research_notes' => 'The words of the request name the RTX 5070.'] + $this->answer('RTX 5070', self::OTHER));

        $draft = ProductDraft::query()->sole();
        $this->assertSame('GIGABYTE GeForce RTX 5070 GAMING OC', $draft->title);
        $this->assertSame([['requirement' => 'model', 'requested' => self::TYPED.' (icecat: GIGABYTE GeForce RTX 5080 GAMING OC 16G)',
            'found' => 'GIGABYTE GeForce RTX 5070 GAMING OC']], array_map(fn (array $row): array => array_diff_key($row, ['evidence' => 1]), ProductRequestContext::stored($draft)['differences']));
        $this->assertSame(2, AiRun::query()->count());
    }

    /** @param array<string, mixed> ...$answers what the model says, one answer after another */
    private function research(array ...$answers): void
    {
        Queue::fake();
        config(['ai.providers.openai.key' => 'test-key', 'services.telegram.bot_token' => 'test-token', 'services.icecat.username' => 'tester']);
        $model = Http::sequence();
        foreach ($answers as $answer) {
            $model->push($this->stream($answer), 200, ['Content-Type' => 'text/event-stream']);
        }
        Http::fake(['api.openai.com/*' => $model, 'live.icecat.biz/*' => Http::response(['data' => ['GeneralInfo' => ['Title' => 'GIGABYTE GeForce RTX 5080 GAMING OC 16G',
            'Brand' => 'GIGABYTE', 'BrandPartCode' => 'GV-N5080GAMING OC-16GD', 'IcecatId' => '42', 'GTIN' => [self::TYPED]]]]),
            '*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $update = TelegramUpdate::query()->create(['update_id' => 962, 'chat_id' => '1', 'telegram_user_id' => '1', 'text' => self::TYPED.' EAN',
            'status' => 'processing', 'payload' => []]);
        $images = $this->mock(ProductImageStorage::class);
        $images->shouldReceive('stage')->andReturn(0);

        (new ResearchProduct($update, app(ProductImageResolver::class), imageStorage: $images))->handle(new Request(['query' => 'RTX 5070 '.self::TYPED]));
    }

    public function test_the_research_is_told_that_a_typed_barcode_outranks_the_words_beside_it(): void
    {
        $this->assertStringContainsString('select the barcode\'s product', preg_replace('/\s+/', ' ', (string) (new ProductResearchAgent)->instructions()));
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  array<string, mixed>  $entry
     * @param  list<array<string, mixed>>  $more
     * @return array<string, mixed>|null
     */
    private function judge(array $answer, string $typed = self::TYPED.' EAN', array $entry = [], array $more = []): ?array
    {
        return app(ProductResearchConfigurationGuard::class)->barcodeConflict($answer, [[...['source' => 'icecat', 'code' => self::TYPED,
            'title' => 'GIGABYTE GeForce RTX 5080 GAMING OC 16G', 'gtins' => [self::TYPED]], ...$entry], ...$more], $typed);
    }

    /** @return array<string, mixed> */
    private function answer(string $chip, ?string $ean): array
    {
        $url = 'https://maker.example/'.str_replace(' ', '-', strtolower($chip)).'-gaming-oc';

        return ['status' => 'found', 'title' => 'GIGABYTE GeForce '.$chip.' GAMING OC', 'brand' => 'GIGABYTE', 'model' => 'GeForce '.$chip.' GAMING OC',
            'product_type' => 'component', 'category' => 'gpu', 'color' => null, 'description' => null, 'research_notes' => null,
            'image_urls' => [], 'confidence' => 0.9, 'primary_source_url' => $url, 'official_source_url' => null,
            'sources' => [['title' => 'GeForce '.$chip.' GAMING OC', 'url' => $url, 'type' => 'manufacturer', 'roles' => ['facts'], 'image_urls' => []]],
            'specifications' => $ean === null ? [] : [['key' => 'ean', 'name' => 'EAN', 'value' => $ean]],
            'selected_identity' => ['basis' => 'full_model', 'model_scope' => 'single_product', 'observed_model' => 'GeForce '.$chip.' GAMING OC',
                'source_url' => $url, 'source_excerpt' => 'GeForce '.$chip.' GAMING OC', 'reason' => 'The maker\'s page of this one card.']];
    }

    /** @param array<string, mixed> $answer */
    private function stream(array $answer): string
    {
        $text = json_encode($answer);

        return implode('', array_map(fn (array $event): string => 'data: '.json_encode($event)."\n\n", [
            ['type' => 'response.created', 'response' => ['id' => 'resp_test', 'model' => 'gpt-5-mini']],
            ['type' => 'response.output_text.delta', 'delta' => $text],
            ['type' => 'response.completed', 'response' => ['id' => 'resp_test', 'model' => 'gpt-5-mini', 'status' => 'completed',
                'output' => [['type' => 'message', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => $text]]]],
                'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
        ]));
    }
}
