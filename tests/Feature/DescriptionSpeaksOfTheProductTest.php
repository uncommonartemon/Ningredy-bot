<?php

namespace Tests\Feature;

use App\Ai\Agents\ProductFormAssistantAgent;
use App\Ai\Agents\ProductResearchAgent;
use App\Ai\Agents\ProductSpecificationReconciliationAgent;
use App\Ai\Agents\ProductSpecificationRepairAgent;
use App\Ai\Agents\TelegramProductUploadAgent;
use App\Ai\Tools\UpdateProduct;
use App\Filament\Resources\ProductDrafts\Pages\EditProductDraft;
use App\Jobs\TranslateProductText;
use App\Models\AiRun;
use App\Models\Category;
use App\Models\ProductDraft;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Products\ProductDraftWorkflow;
use App\Services\Products\ProductImageStorage;
use App\Services\Products\ProductPublicDescription;
use App\Services\Products\SpecificationReconciliationOutcome;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A description speaks of the product, not of the search (decision of 2026-12-17). Buyers read
 * sentences the search wrote to itself, and the guard that knew some of them replaced the whole
 * English text with a list while the Czech and Ukrainian texts kept the prose. The search's text is
 * now cleaned sentence by sentence in every language; a text a person wrote is approved as written.
 */
class DescriptionSpeaksOfTheProductTest extends TestCase
{
    use RefreshDatabase;

    private const string ENGLISH = 'The Fixture Book 14 is a 14-inch laptop with an Intel Core i5-1335U processor and 16 GB of RAM. '
        .'The selected listing identifies it as a new, sealed retail unit. '
        .'Its 512 GB NVMe SSD and Wi-Fi 6E keep everyday work quick. 💻';

    private const string CZECH = 'Fixture Book 14 je 14palcový notebook s procesorem Intel Core i5-1335U a 16 GB RAM. '
        .'Vybraná nabídka jej uvádí jako nový, zapečetěný kus. '
        .'Jeho 512GB SSD NVMe a Wi-Fi 6E zrychlují každodenní práci. 💻';

    private const string UKRAINIAN = 'Fixture Book 14 - це 14-дюймовий ноутбук із процесором Intel Core i5-1335U та 16 GB RAM. '
        .'Вибрана пропозиція вказує, що це новий запечатаний екземпляр. '
        .'Його SSD NVMe на 512 GB і Wi-Fi 6E прискорюють щоденну роботу. 💻';

    private const string SOURCE = 'https://shop.example/fixture-book-14';

    private int $updates = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('public');
        Category::query()->firstOrCreate(['slug' => 'laptops'], ['name' => 'Laptops', 'is_active' => true, 'product_type_affinity' => 'laptop']);
    }

    public function test_approval_leaves_the_same_sentences_out_of_the_english_czech_and_ukrainian_texts(): void
    {
        $draft = $this->searchedDraft(self::ENGLISH, ['cs' => ['title' => 'Fixture Book 14', 'description' => self::CZECH],
            'uk' => ['title' => 'Fixture Book 14', 'description' => self::UKRAINIAN]]);

        $product = app(ProductDraftWorkflow::class)->approve($draft, telegramReviewerId: '12345');

        $this->assertSame('The Fixture Book 14 is a 14-inch laptop with an Intel Core i5-1335U processor and 16 GB of RAM. '
            .'Its 512 GB NVMe SSD and Wi-Fi 6E keep everyday work quick. 💻', $product->description);
        $this->assertSame('Fixture Book 14 je 14palcový notebook s procesorem Intel Core i5-1335U a 16 GB RAM. '
            .'Jeho 512GB SSD NVMe a Wi-Fi 6E zrychlují každodenní práci. 💻', $product->translations['cs']['description']);
        $this->assertSame('Fixture Book 14 - це 14-дюймовий ноутбук із процесором Intel Core i5-1335U та 16 GB RAM. '
            .'Його SSD NVMe на 512 GB і Wi-Fi 6E прискорюють щоденну роботу. 💻', $product->translations['uk']['description']);
        $this->assertStringContainsString('The selected listing identifies it as a new, sealed retail unit.', (string) $draft->fresh()->research_notes);
        $this->assertSame(self::SOURCE, $draft->fresh()->specifications_reconciled_source_url, 'the facts of the card stay checked');
    }

    public function test_a_translation_with_another_number_of_sentences_is_made_again_from_the_clean_text(): void
    {
        $merged = 'Fixture Book 14 - це 14-дюймовий ноутбук із процесором Intel Core i5-1335U та 16 GB RAM, новий і запечатаний. '
            .'Його SSD NVMe на 512 GB і Wi-Fi 6E прискорюють щоденну роботу. 💻';
        $draft = $this->searchedDraft(self::ENGLISH, ['cs' => ['title' => 'Fixture Book 14', 'description' => self::CZECH],
            'uk' => ['title' => 'Fixture Book 14', 'description' => $merged]]);

        $product = app(ProductDraftWorkflow::class)->approve($draft, telegramReviewerId: '12345');

        $this->assertStringNotContainsString('Vybraná nabídka', $product->translations['cs']['description']);
        $this->assertArrayNotHasKey('uk', $product->translations ?? []);
        Queue::assertPushed(TranslateProductText::class, fn (TranslateProductText $job): bool => $job->productId === $product->id);
    }

    public function test_a_hand_written_text_with_used_in_it_is_approved_as_written(): void
    {
        // The admin's form, the chat and an upload are a person's words: the condition the shop
        // writes there is its own choice, not the search speaking.
        config(['services.admin.name' => 'fixture-admin']);
        $this->actingAs(User::factory()->create(['name' => 'fixture-admin', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        $draft = $this->searchedDraft(self::ENGLISH);
        $text = 'Used, tested laptop in excellent condition, taken from a working office. The battery holds a full working day.';

        Livewire::test(EditProductDraft::class, ['record' => $draft->id])
            ->fillForm(['description' => $text])->call('save')->assertHasNoFormErrors();
        $this->assertTrue($draft->fresh()->description_by_person);
        // Editing the card's text asks for the check of facts again; the operator accepts it as it is.
        $product = app(ProductDraftWorkflow::class)->approve($draft->fresh(), telegramReviewerId: '12345', acceptUnreconciled: true);

        $this->assertSame($text, $product->description);
        $this->assertStringNotContainsString('Taken out', (string) $draft->fresh()->research_notes);
    }

    public function test_the_assembled_card_is_cleaned_in_every_language_and_approval_changes_nothing_more(): void
    {
        $draft = $this->searchedDraft('A Fixture Book 14 laptop.');
        $outcome = SpecificationReconciliationOutcome::reconciled(self::SOURCE, 'Fixture Book 14', 'FB14-I5', 'Silver', self::ENGLISH, [], 'Собрано.',
            ['cs' => ['title' => 'Fixture Book 14', 'description' => self::CZECH, 'specifications' => []],
                'uk' => ['title' => 'Fixture Book 14', 'description' => self::UKRAINIAN, 'specifications' => []]]);

        $fields = (new \ReflectionMethod(ProductImageStorage::class, 'reconciliationCardFields'))
            ->invoke(app(ProductImageStorage::class), $draft, $outcome, self::SOURCE, null)['fields'];

        $this->assertStringNotContainsString('listing', $fields['description']);
        $this->assertStringNotContainsString('Vybraná', $fields['translations']['cs']['description']);
        $this->assertStringNotContainsString('Вибрана', $fields['translations']['uk']['description']);
        $this->assertStringContainsString('The selected listing identifies it as a new, sealed retail unit.', $fields['research_notes']);

        ProductDraft::withReconciliationWrite(fn () => ProductDraft::withSearchText(fn () => $draft->update($fields)));
        $product = app(ProductDraftWorkflow::class)->approve($draft->fresh(), telegramReviewerId: '12345');

        $this->assertSame($fields['description'], $product->description);
        $this->assertSame($fields['translations']['cs']['description'], $product->translations['cs']['description']);
        $this->assertSame($fields['translations']['uk']['description'], $product->translations['uk']['description']);
        $this->assertSame(1, substr_count((string) $draft->fresh()->research_notes, 'Taken out of the public description'));
    }

    public function test_an_assembled_card_without_translations_leaves_the_drafts_own_as_they_were(): void
    {
        // They translate an earlier text: taking sentences out of them by the new text's count would cut the wrong ones.
        $earlier = ['cs' => ['title' => 'Fixture Book 14', 'description' => 'Starší popis. Druhá věta. Třetí věta.']];
        $draft = $this->searchedDraft('An earlier text.', $earlier);
        $outcome = SpecificationReconciliationOutcome::reconciled(self::SOURCE, 'Fixture Book 14', 'FB14-I5', null, self::ENGLISH, [], 'Собрано.');

        $fields = (new \ReflectionMethod(ProductImageStorage::class, 'reconciliationCardFields'))
            ->invoke(app(ProductImageStorage::class), $draft, $outcome, self::SOURCE, null)['fields'];

        $this->assertStringNotContainsString('listing', $fields['description']);
        $this->assertSame($earlier, $fields['translations']);
    }

    public function test_the_search_marks_its_own_text_and_every_other_write_of_it_is_a_persons(): void
    {
        $draft = $this->searchedDraft(self::ENGLISH, ['cs' => ['title' => 'Kniha', 'description' => self::CZECH], 'uk' => ['title' => 'Книга', 'description' => self::UKRAINIAN]]);
        $this->assertFalse($draft->description_by_person);

        $draft->update(['research_notes' => 'Checked.', 'translations' => ['uk' => $draft->translations['uk'], 'cs' => $draft->translations['cs']]]);
        $this->assertFalse($draft->fresh()->description_by_person, 'notes and another order of the same translations are no text of anyone');

        $draft->update(['translations' => ['cs' => ['title' => 'Kniha', 'description' => 'Ručně psaný popis.'], 'uk' => $draft->translations['uk']]]);
        $this->assertTrue($draft->fresh()->description_by_person, 'a translated description written by hand');

        ProductDraft::withSearchText(fn () => $draft->update(['description' => 'The search wrote this again.']));
        $this->assertFalse($draft->fresh()->description_by_person);

        $draft->update(['description' => 'Written by hand.']);
        $this->assertTrue($draft->fresh()->description_by_person);

        $upload = $this->searchedDraft('A laptop from the operator\'s photos.');
        $upload->telegramUpdate->update(['payload' => ['_manual_product_upload' => true]]);
        $this->assertTrue($upload->fresh()->describedByPerson(), 'an upload is described in the operator\'s own words');
    }

    public function test_every_agent_that_writes_a_description_reads_the_rule_in_the_same_words(): void
    {
        foreach ([
            'research' => app(ProductResearchAgent::class),
            'assembly of the card' => new ProductSpecificationReconciliationAgent,
            'repair of the card' => new ProductSpecificationRepairAgent,
            'upload from Telegram' => new TelegramProductUploadAgent,
            'form assistant, enrich' => new ProductFormAssistantAgent('enrich'),
            'form assistant, chat' => new ProductFormAssistantAgent('chat'),
        ] as $agent => $instance) {
            $this->assertStringContainsString(ProductPublicDescription::RULE, (string) $instance->instructions(), $agent);
        }

        // The assistant composes one on request: the tool it writes with carries the rule, and dictated words stay as said.
        $written = (string) json_encode((new UpdateProduct(new TelegramUpdate))->schema(new JsonSchemaTypeFactory)['description']->toArray(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString(ProductPublicDescription::RULE, $written);
        $this->assertStringContainsString('Words the person dictated are written as said.', $written);

        // The word buyers read on every third card came from here.
        $this->assertStringNotContainsString('documented benefits', (string) (new ProductSpecificationReconciliationAgent)->instructions());
        $this->assertStringContainsString('a condition they name goes into condition, never into the description',
            (string) preg_replace('/\s+/', ' ', (string) (new TelegramProductUploadAgent)->instructions()));
    }

    /** A draft as research and the assembly of the card leave it, ready to be added. */
    private function searchedDraft(string $description, ?array $translations = null): ProductDraft
    {
        $update = TelegramUpdate::query()->create(['update_id' => 940000 + (++$this->updates), 'chat_id' => '98765', 'telegram_user_id' => '12345',
            'text' => 'Fixture Book 14', 'payload' => [], 'status' => 'completed']);
        $run = AiRun::query()->create(['telegram_update_id' => $update->id, 'provider' => 'local', 'model' => 'fixture', 'status' => 'completed',
            'prompt' => 'Fixture', 'started_at' => now(), 'completed_at' => now()]);
        $draft = ProductDraft::withSearchText(fn (): ProductDraft => ProductDraft::query()->create([
            'telegram_update_id' => $update->id, 'ai_run_id' => $run->id, 'requested_by_telegram_user_id' => '12345',
            'title' => 'Fixture Book 14', 'brand' => 'Fixture', 'model' => 'FB14-I5', 'description' => $description, 'status' => 'pending_review',
            'category' => 'laptops', 'product_type' => 'laptop', 'condition' => 'new', 'specifications' => [], 'translations' => $translations,
            'sources' => [], 'image_urls' => [], 'primary_source_url' => self::SOURCE, 'gallery_status' => 'complete', 'images_staged_at' => now(),
            'specifications_reconciled_source_url' => self::SOURCE]));
        Storage::disk('public')->put("drafts/{$draft->id}/1.jpg", 'fake');
        $draft->media()->create(['disk' => 'public', 'path' => "drafts/{$draft->id}/1.jpg", 'checksum' => hash('sha256', 'fake-'.$draft->id),
            'width' => 1000, 'height' => 800, 'verification_status' => 'verified', 'is_primary' => true, 'sort_order' => 1]);

        return $draft;
    }
}
