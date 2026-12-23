<?php

namespace Tests\Feature;

use App\Ai\Tools\UpdateVariant;
use App\Exceptions\CodeHeldByAnotherProductException;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Support\ConfigurationOptions;
use App\Filament\Support\ProductVariantFormState;
use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\Offers;
use App\Services\Catalog\StockUnits;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use App\Services\Products\ProductCatalogIdentity;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Components\Text;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-13: a configuration is an offer - one condition, one price, and the items sold so. Items of one
 * configuration that are sold otherwise move in one step into a configuration of their own of the same product, and
 * one SKU or EAN in one condition belongs to one product while that product may offer it in several configurations.
 */
class OffersByConditionAndPriceTest extends TestCase
{
    use RefreshDatabase;

    private int $updates = 0;

    public function test_one_code_in_one_condition_belongs_to_one_product_and_its_configurations_may_share_it(): void
    {
        $holder = $this->variant(quantity: 0, extra: ['sku' => 'T14-G4', 'gtin' => '4006381333931']);
        $other = $this->product('Another laptop');

        // Another product with the code in the same condition is a second card of the same thing: refused, the holder named.
        foreach (['sku' => 'T14-G4', 'gtin' => '4006381333931'] as $field => $code) {
            try {
                $other->variants()->create([$field => $code, 'condition' => 'new', 'currency' => 'CZK', 'quantity' => 0]);
                $this->fail("A {$field} of another product was saved.");
            } catch (CodeHeldByAnotherProductException $exception) {
                $this->assertSame([$field, $holder->id], [$exception->field, $exception->holder->id]);
                $this->assertStringContainsString(($field === 'gtin' ? 'EAN ' : 'SKU ').$code.' в состоянии «Новый» уже у товара #'.$holder->product_id.' «Lenovo ThinkPad T14»', $exception->getMessage());
            }
        }
        // In another condition it is another offer of another product.
        $used = $other->variants()->create(['sku' => 'T14-G4', 'gtin' => '4006381333931', 'condition' => 'used', 'currency' => 'CZK', 'quantity' => 0]);
        // A change of condition that brings the code into the holder's place is refused as well.
        $this->assertThrows(fn () => $used->update(['condition' => 'new']), CodeHeldByAnotherProductException::class);
        $this->assertSame('used', $used->fresh()->condition);

        // The holder's own configurations share the code in one condition: the same model at another price.
        $second = $holder->product->variants()->create(['sku' => 'T14-G4', 'gtin' => '4006381333931', 'condition' => 'new', 'price' => 700,
            'currency' => 'CZK', 'quantity' => 0]);
        $this->assertSame(2, ProductVariant::query()->where('sku', 'T14-G4')->where('condition', 'new')->count());
        $second->update(['price' => 650]);
        $this->assertSame('650.00', $second->fresh()->price);
    }

    public function test_the_unique_indexes_of_codes_became_plain_ones_and_come_back_when_rolled_back(): void
    {
        $indexes = fn (): array => collect(Schema::getIndexes('product_variants'))
            ->filter(fn (array $index): bool => in_array($index['columns'], [['sku', 'condition'], ['gtin', 'condition']], true))
            ->mapWithKeys(fn (array $index): array => [implode(',', $index['columns']) => $index['unique']])->sortKeys()->all();
        $this->assertSame(['gtin,condition' => false, 'sku,condition' => false], $indexes());

        $migration = require database_path('migrations/2026_12_13_100000_one_code_in_one_condition_is_one_product.php');
        $migration->down();
        $this->assertSame(['gtin,condition' => true, 'sku,condition' => true], $indexes());
        $migration->up();
        $this->assertSame(['gtin,condition' => false, 'sku,condition' => false], $indexes());
    }

    public function test_the_product_form_names_another_product_holding_a_code_and_lets_its_own_configurations_share_it(): void
    {
        $this->admin();
        $holder = $this->variant(quantity: 0, extra: ['sku' => 'T14-G4']);
        $mine = $this->variant($this->product('Lenovo ThinkPad T14 refurbished'), quantity: 0, extra: ['sku' => 'OWN-1']);
        $used = $this->variant($mine->product, quantity: 0, price: 700, condition: 'used');

        $page = Livewire::test(EditProduct::class, ['record' => $mine->product_id]);
        [$first, $second] = [$this->keyOf($page, $mine), $this->keyOf($page, $used)];
        $page->set("data.variants.$first.sku", 'T14-G4')->call('save')->assertHasFormErrors(["variants.$first.sku"]);
        $this->assertStringContainsString('уже у товара #'.$holder->product_id.' «Lenovo ThinkPad T14»', $page->errors()->first("data.variants.$first.sku"));
        $this->assertSame('OWN-1', $mine->fresh()->sku);

        $page->set("data.variants.$first.sku", 'OWN-1')->set("data.variants.$second.sku", 'OWN-1')->set("data.variants.$second.condition", 'new')
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(2, $mine->product->variants()->where('sku', 'OWN-1')->where('condition', 'new')->count());
    }

    public function test_the_chat_tools_are_refused_a_code_of_another_product_and_write_nothing(): void
    {
        $holder = $this->variant(quantity: 0, extra: ['gtin' => '4006381333931']);
        $mine = $this->variant($this->product('Another laptop'), quantity: 0, extra: ['gtin' => '5901234123457']);
        $sibling = $this->variant($mine->product, quantity: 0, price: 700);
        $database = app(DatabaseOperatorService::class);

        // The database tool: the model refuses, with the holder named; the tool shows that message as it is.
        $plan = $database->prepare([['action' => 'update', 'table' => 'product_variants', 'selection' => ['ids' => [$mine->id]], 'values' => ['gtin' => '4006381333931']]]);
        $this->assertThrows(fn () => $database->execute($plan), CodeHeldByAnotherProductException::class, 'уже у товара #'.$holder->product_id);
        $this->assertSame('5901234123457', $mine->fresh()->gtin);
        // The product's own configurations may share it.
        $database->execute($database->prepare([['action' => 'update', 'table' => 'product_variants', 'selection' => ['ids' => [$sibling->id]], 'values' => ['gtin' => '5901234123457']]]));
        $this->assertSame('5901234123457', $sibling->fresh()->gtin);

        // The variant tool writes nothing either: it refuses in words, with the holder named, instead of a duplicate across products.
        $answer = json_decode((string) (new UpdateVariant($this->ask('Поправь EAN')))->handle(new Request(['variant_id' => $mine->id, 'gtin' => '4006381333931'])), true);
        $this->assertSame([false, $holder->product_id], [$answer['ok'], $answer['held_by']['product_id']]);
        $this->assertSame('5901234123457', $mine->fresh()->gtin);
    }

    public function test_the_catalog_identity_answers_with_the_same_configuration_every_time(): void
    {
        $product = $this->product();
        $older = $this->variant($product, quantity: 0, price: 900, extra: ['sku' => 'T14-G4', 'is_default' => false]);
        $main = $this->variant($product, quantity: 0, price: 700, extra: ['sku' => 'T14-G4', 'is_default' => true]);
        $identity = app(ProductCatalogIdentity::class);
        $wanted = [['key' => 'sku', 'value' => 'T14-G4']];

        // Several configurations share the code in one condition: the main one answers, then the oldest.
        $this->assertSame($main->id, $identity->variant($product->fresh(), $wanted, 'new')?->id);
        $main->update(['is_default' => false]);
        $this->assertSame($older->id, $identity->variant($product->fresh(), $wanted, 'new')?->id);
    }

    public function test_some_items_get_a_configuration_of_their_own_copied_from_theirs(): void
    {
        Storage::fake('public');
        $source = $this->variant(quantity: 3, price: 900, extra: ['name' => 'Black', 'color' => 'Black', 'sku' => 'T14-G4', 'mpn' => '21HD0050CK',
            'gtin' => '4006381333931', 'warranty_months' => 12, 'compare_at_price' => 990, 'translations' => ['en' => ['name' => 'Black']]]);
        [$first, $second, $third] = $source->stockUnits()->orderBy('id')->get()->all();
        $second->update(['purchase_price' => 500, 'supplier' => 'Alza', 'note' => 'A scratch on the lid']);
        $keyboard = AttributeDefinition::query()->create(['label' => 'Keyboard', 'data_type' => 'text', 'is_variant' => true]);
        $source->attributes()->create(['attribute_definition_id' => $keyboard->id, 'value' => 'US Backlit']);
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        $source->update(['group_prices' => [$group->id => 850]]);
        $source->product->media()->create(['product_variant_id' => $source->id, 'type' => 'image', 'disk' => 'public',
            'path' => 'products/'.$source->product_id.'/black.webp']);
        $source->product->sources()->create(['product_variant_id' => $source->id, 'title' => 'Store', 'url' => 'https://example.com/t14', 'domain' => 'example.com']);

        // Two items: the one named, and one more as a sale would choose it - the one nobody described, the newest first.
        $change = app(Offers::class)->sellAs($source, ['quantity' => 2, 'unit_ids' => [$second->id]], 'used', '700');

        $copy = $change->variant->fresh();
        $this->assertSame([true, false, false, 2], [$change->created, $change->removed, $change->itself, $change->moved]);
        $this->assertNotSame($source->id, $copy->id);
        // The same model: name, colour, codes, currency, warranty, translations and characteristics.
        $this->assertSame([$source->product_id, 'Black', 'Black', 'T14-G4', '21HD0050CK', '4006381333931', 'CZK', 12, ['en' => ['name' => 'Black']], true],
            [$copy->product_id, $copy->name, $copy->color, $copy->sku, $copy->mpn, $copy->gtin, $copy->currency, $copy->warranty_months, $copy->translations, $copy->is_active]);
        $this->assertSame([['US Backlit', 'us backlit', null]], AttributeValue::query()->where('product_variant_id', $copy->id)->get()
            ->map(fn (AttributeValue $value): array => [$value->value, $value->normalized_value, $value->product_id])->all());
        // Its own offer: the condition and the price given, no old price, not the main one; its items counted and in stock.
        $this->assertSame(['used', '700.00', null, false, 2, ProductVariant::IN_STOCK],
            [$copy->condition, $copy->price, $copy->compare_at_price, $copy->is_default, $copy->quantity, $copy->stock_status]);
        // Photos, prices for groups and sources stay with the original.
        $this->assertSame([0, 0, 0], [$copy->media()->count(), $copy->groupPrices()->count(), $copy->sources()->count()]);
        $this->assertSame([1, 1, 1, 1], [$source->media()->count(), $source->groupPrices()->count(), $source->sources()->count(), $source->attributes()->count()]);
        // The configuration they left keeps its offer and the one item left.
        $this->assertSame(['new', '900.00', '990.00', true, 1, ProductVariant::IN_STOCK], [$source->fresh()->condition, $source->fresh()->price,
            $source->fresh()->compare_at_price, $source->fresh()->is_default, $source->fresh()->quantity, $source->fresh()->stock_status]);
        $this->assertSame([[$second->id, $third->id], [$first->id]], [$copy->stockUnits()->orderBy('id')->pluck('id')->all(), $source->stockUnits()->pluck('id')->all()]);
        // An item keeps its number, its purchase, its note and its product's name.
        $moved = $second->fresh();
        $this->assertSame([$second->code, '500.00', 'Alza', 'A scratch on the lid', 'Lenovo ThinkPad T14', StockUnit::IN_STOCK],
            [$moved->code, $moved->purchase_price, $moved->supplier, $moved->note, $moved->product_title, $moved->status]);
        $this->assertSame(0, Sale::query()->count());
    }

    public function test_items_join_the_configuration_that_already_offers_them_so_and_prices_compare_as_money(): void
    {
        $source = $this->variant(quantity: 2, price: 900, extra: ['sku' => 'T14-G4']);
        $sibling = $this->variant($source->product, quantity: 1, price: '700.00', condition: 'used', extra: ['sku' => 'T14-G4']);
        [$first] = $source->stockUnits()->orderBy('id')->get()->all();

        // «700» and «700.00» are one price.
        $change = app(Offers::class)->sellAs($source, ['unit_ids' => [$first->id]], 'used', '700');

        $this->assertSame([$sibling->id, false, false, 1], [$change->variant->id, $change->created, $change->removed, $change->moved]);
        $this->assertSame([2, ProductVariant::IN_STOCK, 1, ProductVariant::IN_STOCK], [$sibling->fresh()->quantity, $sibling->fresh()->stock_status,
            $source->fresh()->quantity, $source->fresh()->stock_status]);
        $this->assertSame(2, $source->product->variants()->count());

        // The last item gone, the main configuration stays and says «нет»; the one joined says «в наличии».
        app(Offers::class)->sellAs($source, ['quantity' => 1], 'used', '700.0');
        $this->assertSame([0, ProductVariant::OUT_OF_STOCK, 3, ProductVariant::IN_STOCK], [$source->fresh()->quantity, $source->fresh()->stock_status,
            $sibling->fresh()->quantity, $sibling->fresh()->stock_status]);
    }

    public function test_all_items_without_a_configuration_to_join_change_their_configuration_itself(): void
    {
        $source = $this->variant(quantity: 2, price: 900);
        $units = $source->stockUnits()->pluck('id')->all();

        // Only the price: the condition stays the configuration's own.
        $change = app(Offers::class)->sellAs($source, ['quantity' => 2], price: '850');

        $this->assertSame([$source->id, true, false, false, 2], [$change->variant->id, $change->itself, $change->created, $change->removed, $change->moved]);
        $this->assertSame(['new', '850.00', 2, ProductVariant::IN_STOCK], [$source->fresh()->condition, $source->fresh()->price, $source->fresh()->quantity, $source->fresh()->stock_status]);
        $this->assertSame($units, $source->stockUnits()->orderBy('id')->pluck('id')->all());
        $this->assertSame(1, $source->product->variants()->count());
    }

    public function test_a_configuration_left_with_nothing_of_its_own_is_removed_and_one_with_a_history_stays_sold_out(): void
    {
        $main = $this->variant(quantity: 1, price: 900);
        $used = $this->variant($main->product, quantity: 2, price: 700, condition: 'used');

        // Back to the main offer: the used one had nothing but these items, and it goes.
        $change = app(Offers::class)->sellAs($used, ['quantity' => 2], 'new', '900');
        $this->assertSame([$main->id, true, 2], [$change->variant->id, $change->removed, $change->moved]);
        $this->assertNull(ProductVariant::query()->find($used->id));
        $this->assertSame([3, 1], [$main->fresh()->quantity, $main->product->variants()->count()]);

        // A configuration with an item sold keeps its history: it stays, with nothing in stock.
        $sold = $this->variant($main->product, quantity: 2, price: 650, condition: 'used');
        app(StockUnits::class)->sell($sold->stockUnits()->first(), '650');
        $change = app(Offers::class)->sellAs($sold, ['quantity' => 1], 'new', '900');
        $this->assertFalse($change->removed);
        $this->assertSame([0, ProductVariant::OUT_OF_STOCK, 1], [$sold->fresh()->quantity, $sold->fresh()->stock_status, $sold->stockUnits()->count()]);

        // A configuration with a price for a group of customers is not bare either.
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        $priced = $this->variant($main->product, quantity: 1, price: 600, condition: 'used', extra: ['group_prices' => [$group->id => 550]]);
        $this->assertFalse(app(Offers::class)->sellAs($priced, ['quantity' => 1], 'new', '900')->removed);
        $this->assertNotNull($priced->fresh());
    }

    public function test_a_configuration_of_another_model_currency_or_one_off_sale_is_not_joined(): void
    {
        $source = $this->variant(quantity: 4, price: 900, extra: ['color' => 'Black']);
        $silver = $this->variant($source->product, quantity: 0, price: 700, condition: 'used', extra: ['color' => 'Silver']);
        $euro = $this->variant($source->product, quantity: 0, price: 700, condition: 'used', extra: ['color' => 'Black', 'currency' => 'EUR']);
        $hidden = $this->variant($source->product, quantity: 0, price: 700, condition: 'used', extra: ['color' => 'Black', 'is_active' => false]);

        $change = app(Offers::class)->sellAs($source, ['quantity' => 1], 'used', '700');

        $this->assertTrue($change->created);
        $this->assertNotContains($change->variant->id, [$silver->id, $euro->id, $hidden->id]);
        $this->assertSame(['Black', 'CZK', true], [$change->variant->color, $change->variant->currency, $change->variant->is_active]);
    }

    public function test_a_change_that_cannot_be_made_is_refused_under_its_field_and_writes_nothing(): void
    {
        $source = $this->variant(quantity: 2, price: 900, extra: ['sku' => 'T14-G4']);
        $stranger = $this->variant($this->product('Another laptop'), quantity: 1);
        $this->variant($this->product('Holder of the used one'), quantity: 0, condition: 'used', extra: ['sku' => 'T14-G4']);
        $refused = function (array $line, mixed $condition, mixed $price, string $field, ?string $words = null) use ($source): void {
            try {
                app(Offers::class)->sellAs($source, $line, $condition, $price);
                $this->fail("Expected a refusal under {$field}.");
            } catch (ValidationException $exception) {
                $this->assertSame([$field], array_keys($exception->errors()));
                if ($words !== null) {
                    $this->assertStringContainsString($words, $exception->errors()[$field][0]);
                }
            }
        };

        $refused(['quantity' => 1], 'broken', '700', 'condition');
        $refused(['quantity' => 1], 'used', '-1', 'price');
        $refused(['quantity' => 1], 'used', 'seven hundred', 'price');
        // The same condition and price: nothing to change.
        $refused(['quantity' => 1], 'new', '900.00', 'price', 'менять нечего');
        $refused(['quantity' => 1], null, null, 'price', 'менять нечего');
        $refused(['quantity' => 3], 'used', '700', 'quantity');
        $refused(['unit_ids' => [$stranger->stockUnits()->value('id')]], 'used', '700', 'unit_ids');
        // Another product holds the code in the condition wanted: said under the condition, with that product named.
        $refused(['quantity' => 1], 'used', '700', 'condition', 'уже у товара');
        $this->assertSame([1, 2, 'new', '900.00'], [$source->product->variants()->count(), $source->fresh()->quantity, $source->fresh()->condition, $source->fresh()->price]);
    }

    public function test_prices_for_customer_groups_go_where_the_items_go_and_never_come_from_the_dearer_offer(): void
    {
        $wholesale = CustomerGroup::query()->create(['name' => 'Wholesale']);
        $partners = CustomerGroup::query()->create(['name' => 'Partners']);
        $prices = fn (ProductVariant $variant): array => $variant->groupPrices()->orderBy('customer_group_id')->pluck('price', 'customer_group_id')->all();

        // A configuration made for the items gets exactly what was typed; empty is the ordinary price.
        $source = $this->variant(quantity: 3, price: 900, extra: ['group_prices' => [$wholesale->id => 850, $partners->id => 800]]);
        $copy = app(Offers::class)->sellAs($source, ['quantity' => 1], 'used', '700', [$wholesale->id => '650', $partners->id => null])->variant;
        $this->assertSame([$wholesale->id => '650.00'], $prices($copy));
        $this->assertSame([$wholesale->id => '850.00', $partners->id => '800.00'], $prices($source));

        // The items join a configuration that exists: a typed price replaces its own, an empty field leaves it.
        $copy->update(['group_prices' => [$wholesale->id => 650, $partners->id => 600]]);
        app(Offers::class)->sellAs($source, ['quantity' => 1], 'used', '700', [$wholesale->id => '640', $partners->id => '']);
        $this->assertSame([$wholesale->id => '640.00', $partners->id => '600.00'], $prices($copy));

        // The configuration itself is priced anew: a typed price is written, an empty one takes the group's away.
        $alone = $this->variant($this->product('Another laptop'), quantity: 1, price: 900, extra: ['group_prices' => [$wholesale->id => 850, $partners->id => 800]]);
        app(Offers::class)->sellAs($alone, ['quantity' => 1], 'used', '700', [$wholesale->id => '600', $partners->id => null]);
        $this->assertSame([$wholesale->id => '600.00'], $prices($alone));
        // Said nothing about them, nothing of them changes.
        app(Offers::class)->sellAs($alone, ['quantity' => 1], 'refurbished', '750');
        $this->assertSame([$wholesale->id => '600.00'], $prices($alone));
        // A price for a group that is not money is refused under its own field.
        $this->assertThrows(fn () => app(Offers::class)->sellAs($alone, ['quantity' => 1], 'used', '700', [$wholesale->id => 'cheap']),
            fn (ValidationException $exception): bool => array_keys($exception->errors()) === ["group_prices.{$wholesale->id}"]);
    }

    public function test_an_item_stays_with_its_product(): void
    {
        $source = $this->variant(quantity: 1);
        $other = $this->variant($this->product('Another laptop'), quantity: 0);
        $unit = $source->stockUnits()->sole();

        $this->assertThrows(fn () => $unit->update(['product_variant_id' => $other->id]), ValidationException::class);
        $this->assertSame($source->id, $unit->fresh()->product_variant_id);
    }

    public function test_the_button_stands_on_a_saved_configuration_with_saved_items_in_stock(): void
    {
        $this->admin();
        $source = $this->variant(quantity: 2, price: 900);
        $empty = $this->variant($source->product, quantity: 0, price: 700, condition: 'used');
        $page = Livewire::test(EditProduct::class, ['record' => $source->product_id]);

        $page->assertActionVisible(TestAction::make('offerUnits')->schemaComponent('variants.'.$this->keyOf($page, $source).'.stockUnitsSection'));
        $this->assertSame([true, false], [$this->offerButton($page, $this->keyOf($page, $source))->isVisible(), $this->offerButton($page, $this->keyOf($page, $empty))->isVisible()]);
        // A row added and not saved is not an item of the shop yet.
        $page->callAction(TestAction::make('add')->schemaComponent('variants.'.$this->keyOf($page, $empty).'.stock_units'));
        $this->assertFalse($this->offerButton($page, $this->keyOf($page, $empty))->isVisible());
        // Nor is a block not saved yet a configuration to take items from.
        $page->callAction(TestAction::make('add')->schemaComponent('variants'));
        $this->assertFalse($this->offerButton($page, (string) array_key_last($page->get('data.variants')))->isVisible());

        $create = Livewire::test(CreateProduct::class);
        $this->assertFalse($this->offerButton($create, (string) array_key_first($create->get('data.variants')))->isVisible());
    }

    public function test_the_window_saves_the_form_first_moves_the_ticked_items_and_reads_the_form_again(): void
    {
        $this->admin();
        $source = $this->variant(quantity: 3, price: 900);
        $product = $source->product;
        [$first, $second, $third] = $source->stockUnits()->orderBy('id')->get()->all();
        $first->update(['purchase_price' => 500, 'supplier' => 'Alza']);
        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        $button = fn (ProductVariant $variant): TestAction => TestAction::make('offerUnits')
            ->schemaComponent('variants.'.$this->keyOf($page, $variant).'.stockUnitsSection');

        // Typed and not saved: the window saves the form first, so neither is lost.
        $key = $this->keyOf($page, $source);
        $page->set('data.title', 'Lenovo ThinkPad T14 Gen 4');
        $row = (string) collect($page->get("data.variants.$key.stock_units"))->search(fn (array $row): bool => ($row['id'] ?? null) === $third->id);
        $page->set("data.variants.$key.stock_units.$row.note", 'Box missing');

        $page->mountAction($button($source));
        $data = fn (): array => $page->instance()->mountedActions[0]['data'];
        $this->assertSame([1, [], 'new', 900.0], [$data()['quantity'], $data()['unit_ids'], $data()['condition'], $data()['price']]);
        // The window says what the block says: there is nothing to tell yet, and no line.
        $this->assertNull($this->outcome($page));
        // Each item says what it was bought for and from whom.
        $this->assertSame(ConfigurationOptions::units($source->id), $this->window($page, CheckboxList::class, 'unit_ids')->getOptions());
        $this->assertStringContainsString('500 · Alza', ConfigurationOptions::units($source->id)[$first->id]);

        // Ticking raises the count, and the line says what will happen before it does.
        $page->setActionData(['unit_ids' => [$first->id, $second->id], 'condition' => 'used', 'price' => '700']);
        $this->assertSame(2, (int) $data()['quantity']);
        $this->assertSame('В новый вариант «Б/у · 700 CZK» перейдёт 2 шт. На сайте его можно выбрать отдельно.', $this->outcome($page));
        $page->callMountedAction()->assertHasNoActionErrors()->assertNotified('2 шт. теперь отдельным вариантом: '.$this->inOnePiece('Б/у · 700 CZK'));

        $copy = $product->variants()->where('condition', 'used')->sole();
        $this->assertSame(['Lenovo ThinkPad T14 Gen 4', 'Box missing'], [$product->fresh()->title, $third->fresh()->note]);
        $this->assertSame([[$first->id, $second->id], [$third->id]], [$copy->stockUnits()->orderBy('id')->pluck('id')->all(), $source->stockUnits()->pluck('id')->all()]);
        // The form reads the books again: both blocks, each named by what it offers, each with its own rows.
        $this->assertSame([$source->id => 'Новый · 900 CZK', $copy->id => 'Б/у · 700 CZK'], $this->labels($page));
        // The main configuration stays first, the variant made for the items comes after it.
        $this->assertSame([$source->id, $copy->id], array_column($page->get('data.variants'), 'id'));
        $this->assertSame([1, 2], [count($page->get('data.variants.'.$this->keyOf($page, $source).'.stock_units')),
            count($page->get('data.variants.'.$this->keyOf($page, $copy).'.stock_units'))]);

        // One more item into the same variant: the line says it joins one that exists.
        $page->mountAction($button($source))->setActionData(['quantity' => 1, 'condition' => 'used', 'price' => '700']);
        $this->assertSame('В вариант «Б/у · 700 CZK», который уже есть у этого товара, перейдёт 1 шт.', $this->outcome($page));
        $page->callMountedAction()->assertHasNoActionErrors()->assertNotified('1 шт. теперь в варианте: '.$this->inOnePiece('Б/у · 700 CZK'));
        // The main configuration keeps its history of offers, and says «нет» with nothing in stock.
        $this->assertSame([0, ProductVariant::OUT_OF_STOCK, 3], [$source->fresh()->quantity, $source->fresh()->stock_status, $copy->fresh()->quantity]);
        $this->assertSame(ProductVariant::OUT_OF_STOCK, $page->get('data.variants.'.$this->keyOf($page, $source).'.stock_status'));

        // All of them back: the variant made for them had nothing else, and it goes.
        $page->mountAction($button($copy))->setActionData(['unit_ids' => [$first->id, $second->id, $third->id], 'condition' => 'new', 'price' => '900']);
        $this->assertSame('В вариант «Новый · 900 CZK», который уже есть у этого товара, перейдёт 3 шт. Эта конфигурация опустеет и будет удалена.', $this->outcome($page));
        $page->callMountedAction()->assertHasNoActionErrors()
            ->assertNotified('3 шт. теперь в варианте: '.$this->inOnePiece('Новый · 900 CZK'));
        $this->assertNull(ProductVariant::query()->find($copy->id));
        $this->assertSame([$source->id => 'Новый · 900 CZK'], $this->labels($page));

        // Saving the form afterwards changes nothing: no configuration goes or comes again, the items stay where they went.
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame([1, 3, ProductVariant::IN_STOCK, 0], [$product->variants()->count(), $source->fresh()->quantity, $source->fresh()->stock_status, Sale::query()->count()]);
        $this->assertSame(3, $source->stockUnits()->inStock()->count());
    }

    /**
     * Decision of 2026-12-19: the site offers a variant only with a price. The window promises a choice on the site only
     * to a variant that will have one; a variant made without a price, or at zero, is told it is not offered.
     */
    public function test_the_window_promises_the_site_only_to_a_variant_made_with_a_price(): void
    {
        $this->admin();
        $unpriced = $this->variant(quantity: 3, price: null);
        $page = Livewire::test(EditProduct::class, ['record' => $unpriced->product_id]);
        $page->mountAction(TestAction::make('offerUnits')->schemaComponent('variants.'.$this->keyOf($page, $unpriced).'.stockUnitsSection'))
            ->setActionData(['quantity' => 1, 'condition' => 'used', 'price' => '']);
        $this->assertSame('В новый вариант «Б/у» перейдёт 1 шт. Без цены он на сайте не предлагается.', $this->outcome($page));
        $page->setActionData(['price' => '700']);
        $this->assertSame('В новый вариант «Б/у · 700 CZK» перейдёт 1 шт. На сайте его можно выбрать отдельно.', $this->outcome($page));

        $priced = $this->variant($this->product('Lenovo ThinkPad T16'), quantity: 3, price: 900);
        $page = Livewire::test(EditProduct::class, ['record' => $priced->product_id]);
        $page->mountAction(TestAction::make('offerUnits')->schemaComponent('variants.'.$this->keyOf($page, $priced).'.stockUnitsSection'))
            ->setActionData(['quantity' => 1, 'condition' => 'used', 'price' => '0']);
        $this->assertStringEndsWith('перейдёт 1 шт. Без цены он на сайте не предлагается.', (string) $this->outcome($page));
    }

    public function test_prices_for_groups_typed_in_the_window_land_on_the_variant_made_and_the_form_shows_them(): void
    {
        $this->admin();
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        $source = $this->variant(quantity: 2, price: 900, extra: ['group_prices' => [$group->id => 850]]);
        $page = Livewire::test(EditProduct::class, ['record' => $source->product_id]);

        $page->mountAction(TestAction::make('offerUnits')->schemaComponent('variants.'.$this->keyOf($page, $source).'.stockUnitsSection'));
        // Empty at first: the source's price for the group was for dearer items.
        $this->assertSame([$group->id => null], $page->instance()->mountedActions[0]['data']['group_prices']);
        $this->assertNull($this->outcome($page));
        // A group's price alone does not make another offer of the items, and the line says so.
        $page->setActionData(['group_prices' => [$group->id => '650']]);
        $this->assertSame('У этой конфигурации уже такие состояние и цена: менять нечего.', $this->outcome($page));
        $page->setActionData(['quantity' => 1, 'condition' => 'used', 'price' => '700', 'group_prices' => [$group->id => '650']])
            ->callMountedAction()->assertHasNoActionErrors();

        $copy = $source->product->variants()->where('condition', 'used')->sole();
        $this->assertSame(['650.00', '850.00'], [$copy->groupPrices()->value('price'), $source->groupPrices()->value('price')]);
        $this->assertSame([650.0, 850.0], [$page->get('data.variants.'.$this->keyOf($page, $copy).".group_prices.{$group->id}"),
            $page->get('data.variants.'.$this->keyOf($page, $source).".group_prices.{$group->id}")]);
    }

    public function test_a_form_that_cannot_be_saved_moves_nothing(): void
    {
        $this->admin();
        $source = $this->variant(quantity: 3, price: 900);
        $nothingMoved = fn () => $this->assertSame([1, 3, 'Lenovo ThinkPad T14'],
            [$source->product->variants()->count(), $source->stockUnits()->inStock()->count(), $source->product->fresh()->title]);

        // A required field left empty: the form's own error stays under it, and the items stay where they are.
        $page = Livewire::test(EditProduct::class, ['record' => $source->product_id]);
        $button = TestAction::make('offerUnits')->schemaComponent('variants.'.$this->keyOf($page, $source).'.stockUnitsSection');
        $page->set('data.title', '');
        $page->mountAction($button)->setActionData(['quantity' => 1, 'condition' => 'used', 'price' => '700'])->callMountedAction();
        $page->assertHasFormErrors(['title'])->assertNotified('Штуки не перенесены: карточка не сохранилась');
        $nothingMoved();

        // The card changed since the form was opened: the form is not saved over that change, and nothing moves.
        $page = Livewire::test(EditProduct::class, ['record' => $source->product_id]);
        $source->product->update(['description' => 'Written elsewhere meanwhile']);
        $page->mountAction($button)->setActionData(['quantity' => 1, 'condition' => 'used', 'price' => '700'])->callMountedAction();
        $page->assertHasFormErrors(['title'])->assertNotified('Штуки не перенесены: карточка не сохранилась');
        $nothingMoved();
        $this->assertSame('Written elsewhere meanwhile', $source->product->fresh()->description);
    }

    public function test_the_block_is_named_by_its_name_condition_and_price(): void
    {
        $this->assertSame('Black · Б/у · 700 CZK', ProductVariantFormState::label(['name' => 'Black', 'condition' => 'used', 'price' => '700.00', 'currency' => 'CZK']));
        // The name every configuration has by default tells nothing, and a price not typed is not shown.
        $this->assertSame('Новый', ProductVariantFormState::label(['name' => ProductVariant::DEFAULT_NAME, 'condition' => 'new', 'price' => null, 'currency' => 'CZK']));
        $this->assertSame('Конфигурация товара', ProductVariantFormState::label([]));
    }

    private function keyOf(Testable $page, ProductVariant $variant): string
    {
        return (string) collect($page->get('data.variants'))->search(fn (array $state): bool => ($state['id'] ?? null) === $variant->id);
    }

    /** @return array<int|string, string> the blocks' headings, by the configuration each block shows */
    private function labels(Testable $page): array
    {
        $repeater = $page->instance()->getSchema('form')->getComponent(fn ($component): bool => $component instanceof Repeater && $component->getName() === 'variants');
        $labels = [];
        foreach ($page->get('data.variants') as $key => $state) {
            $labels[$state['id'] ?? (string) $key] = (string) $repeater->getItemLabel((string) $key);
        }
        ksort($labels);

        return $labels;
    }

    /**
     * The button over a block's table of items. Filament's own helpers do not find a hidden button of a section's
     * heading, so the section is asked for it.
     */
    private function offerButton(Testable $page, string $key): Action
    {
        $section = $page->instance()->getSchema('form')->getComponent("variants.$key.stockUnitsSection", withHidden: true);

        return collect($section->getHeaderActions())->first(fn (mixed $action): bool => $action instanceof Action && $action->getName() === 'offerUnits');
    }

    /** The line under the window's fields that says what will happen; null while it is hidden. */
    private function outcome(Testable $page): ?string
    {
        $line = collect($page->instance()->getSchema('mountedActionSchema0')->getFlatComponents(withHidden: true))
            ->first(fn ($component): bool => $component instanceof Text && str_ends_with((string) $component->getKey(), 'offerOutcome'));

        return $line === null || $line->isHidden() ? null : (string) $line->getContent();
    }

    /** A variant's label as a notification shows it: no space to break at, the slash held to the letter after it. */
    private function inOnePiece(string $label): string
    {
        return str_replace([' ', '/'], ["\u{00A0}", "/\u{2060}"], $label);
    }

    /**
     * @template TField
     *
     * @param  class-string<TField>  $class
     * @return TField
     */
    private function window(Testable $page, string $class, string $name): mixed
    {
        return collect($page->instance()->getSchema('mountedActionSchema0')->getFlatFields(withHidden: true))
            ->first(fn ($field): bool => $field instanceof $class && str_ends_with($field->getStatePath(), $name));
    }

    private function product(string $title = 'Lenovo ThinkPad T14'): Product
    {
        return Product::query()->create(['title' => $title, 'category_id' => Category::query()->where('slug', 'laptops')->value('id'),
            'product_type' => 'laptop', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);
    }

    /** @param  array<string, mixed>  $extra */
    private function variant(?Product $product = null, int $quantity = 3, int|string|null $price = 900, string $condition = 'new', array $extra = []): ProductVariant
    {
        $product ??= $this->product();

        return $product->variants()->create(['condition' => $condition, 'price' => $price, 'currency' => 'CZK', 'quantity' => $quantity,
            'stock_status' => $quantity > 0 ? ProductVariant::IN_STOCK : ProductVariant::OUT_OF_STOCK,
            'is_default' => ! $product->variants()->exists(), 'is_active' => true, ...$extra]);
    }

    private function ask(string $text): TelegramUpdate
    {
        return TelegramUpdate::create(['update_id' => 940000 + (++$this->updates), 'chat_id' => '98765', 'telegram_user_id' => '12345',
            'text' => $text, 'payload' => [], 'status' => 'processing']);
    }

    private function admin(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }
}
