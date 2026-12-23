<?php

namespace Tests\Feature;

use App\Ai\Agents\AttributeKeeperAgent;
use App\Filament\Resources\Brands\Pages\CreateBrand;
use App\Filament\Resources\Brands\Pages\EditBrand;
use App\Models\AiRun;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductDraft;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\CatalogCorrections;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use App\Services\Products\ProductCatalogIdentity;
use App\Services\Products\ProductDraftWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Decision of 2026-12-19: one maker is one brand. Research wrote the same maker as it found it on a page, so the
 * catalog held «WD» next to «Western Digital». A list of corrections joins them; the name that goes stays as another
 * spelling of the brand, and whoever names a brand afterwards - an approved card, the admin, the chat - gets the brand
 * that answers to the name instead of a second one. A name nobody spells so is still a new brand.
 */
class BrandSpellingsTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Queue::fake();
        AttributeKeeperAgent::fake(fn () => throw new RuntimeException('must not be asked'))->preventStrayPrompts();
    }

    public function test_a_list_joins_two_brands_and_the_name_that_goes_stays_as_another_spelling(): void
    {
        $short = Brand::query()->create(['name' => 'WD', 'slug' => 'wd', 'aliases' => ['WDC']]);
        $western = Brand::query()->create(['name' => 'Western Digital', 'slug' => 'western-digital']);
        $products = [$this->product($short), $this->product($short), $this->product($western)];
        $plan = ['brands' => [['id' => 'wd', 'brand' => 'WD', 'into' => 'Western Digital']]];

        $result = app(CatalogCorrections::class)->run($plan, true);

        $this->assertSame(['«WD» → «Western Digital»: товаров 2; «WD» осталось другим написанием «Western Digital»'], array_column($result['done'], 'text'));
        foreach ($products as $product) {
            $this->assertSame($western->id, $product->fresh()->brand_id);
        }
        // The emptied brand goes; its name and its own other spellings stay with the brand it joined.
        $this->assertNull($short->fresh());
        $this->assertSame(['WD', 'WDC'], $western->fresh()->aliases);
        // A card approved afterwards under the name that went gets the brand that stayed, not a new «WD».
        $card = app(ProductDraftWorkflow::class)->approve($this->draft('WD', 'Elements 15'));
        $this->assertSame($western->id, $card->brand_id);
        $this->assertSame(1, Brand::query()->count());

        $again = app(CatalogCorrections::class)->run($plan, true);

        $this->assertSame([['list' => 'brands', 'line' => 'wd', 'text' => '«WD» уже написание бренда «Western Digital»']], $again['skipped']);
    }

    public function test_one_list_joins_the_brands_and_the_same_names_among_the_values(): void
    {
        $short = Brand::query()->create(['name' => 'WD', 'slug' => 'wd']);
        $western = Brand::query()->create(['name' => 'Western Digital', 'slug' => 'western-digital']);
        $brand = AttributeDefinition::query()->firstOrCreate(['key' => 'brand'], ['label' => 'Brand', 'data_type' => 'text']);
        [$first, $second, $third] = [$this->product($short), $this->product($short), $this->product($western)];
        $values = array_map(fn (Product $product, string $name): AttributeValue => AttributeValue::query()->create([
            'attribute_definition_id' => $brand->id, 'product_id' => $product->id, 'value' => $name]), [$first, $second, $third], ['WD', 'WD', 'Western Digital']);

        // A value may repeat only the brand its product has, so the products change their brand before their values do.
        $result = app(CatalogCorrections::class)->run([
            'values' => [['id' => 'value', 'do' => 'write', 'value_id' => $values[0]->id, 'product' => $first->id, 'key' => 'brand', 'value' => 'WD', 'to' => 'Western Digital']],
            'joins' => [['id' => 'join', 'category' => 'ssd', 'key' => 'brand', 'from' => 'WD', 'to' => 'Western Digital']],
            'brands' => [['id' => 'brand', 'brand' => 'WD', 'into' => 'Western Digital']],
        ], true);

        $this->assertSame([[], ['brand', 'value', 'join']], [$result['skipped'], array_column($result['done'], 'line')]);
        foreach ([$first, $second, $third] as $at => $product) {
            $this->assertSame([$western->id, 'Western Digital'], [$product->fresh()->brand_id, $values[$at]->fresh()->value]);
        }
    }

    public function test_a_card_approved_under_another_spelling_gets_that_brand_and_a_new_name_makes_a_brand_of_its_own(): void
    {
        $hp = Brand::query()->create(['name' => 'Hewlett-Packard', 'slug' => 'hewlett-packard', 'aliases' => ['HP']]);

        $first = app(ProductDraftWorkflow::class)->approve($this->draft('HP', 'EliteBook 840 G10'));
        $second = app(ProductDraftWorkflow::class)->approve($this->draft('hp', 'ProBook 450 G9'));
        $third = app(ProductDraftWorkflow::class)->approve($this->draft('Framework', 'Laptop 13'));

        $this->assertSame([$hp->id, $hp->id], [$first->brand_id, $second->brand_id]);
        $this->assertSame(['Framework', 'framework'], [$third->brand->name, $third->brand->slug]);
        $this->assertSame(2, Brand::query()->count());
        // Nothing is guessed by likeness: another name is another maker until somebody says otherwise.
        $this->assertNull(Brand::spelledAs('HP Inc'));
    }

    public function test_a_card_under_another_spelling_finds_the_item_its_brand_already_sells(): void
    {
        $western = Brand::query()->create(['name' => 'Western Digital', 'slug' => 'western-digital']);
        $drive = $this->product($western, ['title' => 'Western Digital Black SN770 1TB', 'model' => 'SN770'], ['mpn' => 'WDS100T3X0E']);
        $card = ['brand' => 'WD', 'model' => 'Black SN770', 'title' => 'WD Black SN770 1TB NVMe', 'specifications' => [['key' => 'mpn', 'value' => 'WDS100T3X0E']]];

        // Until «WD» is known as Western Digital, the card is another maker's item.
        $this->assertNull(app(ProductCatalogIdentity::class)->find($card));

        $western->update(['aliases' => ['WD']]);

        $this->assertSame($drive->id, app(ProductCatalogIdentity::class)->find($card)?->id);
    }

    public function test_one_maker_is_one_brand_whoever_writes_the_name(): void
    {
        $western = Brand::query()->create(['name' => 'Western Digital', 'slug' => 'western-digital',
            'aliases' => [' WD ', 'wd', 'Western  Digital', 'WD Blue', 42]]);

        // Other spellings are kept as written, once each, never the brand's own name.
        $this->assertSame(['WD', 'WD Blue'], $western->aliases);
        $this->assertSame([$western->id, $western->id, $western->id], [Brand::named('  western   digital ')?->id, Brand::named('wd')?->id,
            Brand::spelledAs('Western-Digital')?->id]);
        $this->assertNull(Brand::named('  '));
        $this->assertSame(1, Brand::query()->count());

        $this->expectExceptionMessage(__('«:name» — это бренд «:other»: один производитель — один бренд.', ['name' => 'WD', 'other' => 'Western Digital']));
        Brand::query()->create(['name' => 'WD', 'slug' => 'wd']);
    }

    public function test_the_admin_form_keeps_other_spellings_and_refuses_one_another_brand_answers_to(): void
    {
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        $western = Brand::query()->create(['name' => 'Western Digital', 'slug' => 'western-digital', 'aliases' => ['WD']]);
        Brand::query()->create(['name' => 'Seagate', 'slug' => 'seagate']);

        Livewire::test(EditBrand::class, ['record' => $western->id])
            ->assertSet('data.aliases', ['WD'])
            ->set('data.aliases', ['WD', 'WDC'])->call('save')->assertHasNoFormErrors();
        $this->assertSame(['WD', 'WDC'], $western->fresh()->aliases);

        // A spelling another brand answers to is said under the field, and nothing is written.
        Livewire::test(EditBrand::class, ['record' => $western->id])
            ->set('data.aliases', ['WD', 'seagate'])->call('save')->assertHasFormErrors(['aliases']);
        $this->assertSame(['WD', 'WDC'], $western->fresh()->aliases);
        Livewire::test(CreateBrand::class)->set('data.name', 'wd')->call('create')->assertHasFormErrors(['name']);
        $this->assertSame(2, Brand::query()->count());
    }

    public function test_the_chat_writes_other_spellings_and_is_refused_one_another_brand_answers_to(): void
    {
        $western = Brand::query()->create(['name' => 'Western Digital', 'slug' => 'western-digital']);
        Brand::query()->create(['name' => 'Seagate', 'slug' => 'seagate']);
        $service = app(DatabaseOperatorService::class);
        $context = TelegramUpdate::query()->create(['update_id' => 940001, 'chat_id' => '98765', 'telegram_user_id' => '12345',
            'text' => 'WD — это Western Digital', 'payload' => [], 'status' => 'processing']);
        $update = fn (array $aliases): array => $service->prepare([['action' => 'update', 'table' => 'brands',
            'selection' => ['ids' => [$western->id]], 'values' => ['aliases' => $aliases]]], $context);

        $service->execute($update(['WD']), $context);

        $this->assertSame(['WD'], $western->fresh()->aliases);
        $this->assertSame([['id' => $western->id, 'aliases' => ['WD']]], $service->query('brands', ['ids' => [$western->id]], ['id', 'aliases'], context: $context)['rows']);
        try {
            $service->execute($update(['WD', 'Seagate']), $context);
            $this->fail('A spelling of another brand was written.');
        } catch (RuntimeException $exception) {
            $this->assertSame(__('«:name» — это бренд «:other»: один производитель — один бренд.', ['name' => 'Seagate', 'other' => 'Seagate']), $exception->getMessage());
        }
        $this->assertSame(['WD'], $western->fresh()->aliases);
    }

    private function product(Brand $brand, array $fields = [], array $variant = []): Product
    {
        $number = ++$this->sequence;
        $product = Product::query()->create(['title' => 'Brand fixture '.$number, 'brand_id' => $brand->id,
            'category_id' => Category::query()->where('slug', 'ssd')->value('id'), 'product_type' => 'component', 'status' => 'published',
            'is_active' => true, 'published_at' => now(), ...$fields]);
        $product->variants()->create(['condition' => 'new', 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock',
            'is_default' => true, 'is_active' => true, 'price' => 1000, ...$variant]);

        return $product;
    }

    private function draft(string $brand, string $model): ProductDraft
    {
        $number = ++$this->sequence;
        $update = TelegramUpdate::query()->create(['update_id' => 890000 + $number, 'telegram_user_id' => '42', 'chat_id' => '900',
            'message_id' => $number, 'text' => 'Brand fixture '.$number, 'payload' => [], 'status' => 'completed']);
        $run = AiRun::query()->create(['telegram_update_id' => $update->id, 'provider' => 'openai', 'model' => 'test-fixture',
            'status' => 'completed', 'prompt' => 'Brand fixture', 'started_at' => now(), 'completed_at' => now()]);
        $draft = ProductDraft::query()->create([
            'telegram_update_id' => $update->id, 'ai_run_id' => $run->id, 'requested_by_telegram_user_id' => '42',
            'status' => 'pending_review', 'title' => $brand.' '.$model, 'brand' => $brand, 'model' => $model,
            'description' => 'A fixture laptop.', 'product_type' => 'laptop', 'category' => 'laptops',
            'specifications' => [['key' => 'cpu', 'name' => 'Processor', 'value' => 'Intel Core i5', 'group' => null,
                'source_url' => 'https://source.example/product', 'source_excerpt' => 'Processor: Intel Core i5.']],
            'sources' => [['title' => 'Fixture source', 'url' => 'https://source.example/product']], 'image_urls' => [],
            'confidence' => 0.95, 'primary_source_url' => 'https://source.example/product',
            'specifications_reconciled_source_url' => 'https://source.example/product',
        ]);
        $draft->media()->create(['disk' => 'public', 'path' => 'drafts/'.$draft->id.'/verified.webp',
            'source_url' => 'https://source.example/product.webp', 'role' => 'primary', 'mime_type' => 'image/webp',
            'width' => 4096, 'height' => 4096, 'file_size' => 1, 'checksum' => hash('sha256', 'brand-'.$number),
            'verification_status' => 'verified', 'sort_order' => 0, 'is_primary' => true]);

        return $draft;
    }
}
