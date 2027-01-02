<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockUnit;
use App\Models\User;
use App\Services\Catalog\Sales;
use App\Services\Catalog\StockUnits;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-12: what the storefront says about a configuration follows its items. The last item gone turns
 * «в наличии» into «нет», items there again are «в наличии», whoever moved the stock - a form, a button, a sale, a
 * write-off, a purchase, the chat. The site used to go on saying «в наличии» with nothing left, and «нет» after a
 * purchase. The word moves only when the number of items crosses zero, and a word chosen in the same save is kept.
 */
class AvailabilityFollowsUnitsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_last_item_sold_turns_in_stock_into_out_of_stock(): void
    {
        $variant = $this->variant(quantity: 2);
        [$first, $second] = $variant->stockUnits()->orderBy('id')->get()->all();

        // One of two sold: there is still an item, and the site still says so.
        app(Sales::class)->record([['unit_ids' => [$first->id]]]);
        $this->assertSame([1, ProductVariant::IN_STOCK], [$variant->fresh()->quantity, $variant->fresh()->stock_status]);
        app(StockUnits::class)->sell($second, '900');
        $this->assertSame([0, ProductVariant::OUT_OF_STOCK], [$variant->fresh()->quantity, $variant->fresh()->stock_status]);

        // A sale of the whole stock in one deal, by the configuration and a quantity.
        $other = $this->variant(quantity: 2);
        app(Sales::class)->record([['variant_id' => $other->id, 'quantity' => 2]]);
        $this->assertSame([0, ProductVariant::OUT_OF_STOCK], [$other->fresh()->quantity, $other->fresh()->stock_status]);
    }

    public function test_the_last_item_written_off_says_out_of_stock_and_a_word_chosen_for_no_item_stays(): void
    {
        $stock = app(StockUnits::class);
        $variant = $this->variant(quantity: 1);
        $stock->writeOff($variant->stockUnits()->sole(), ['reason' => 'Разбит экран']);
        $this->assertSame(ProductVariant::OUT_OF_STOCK, $variant->fresh()->stock_status);

        // «Предзаказ» and «уточнить» were chosen to be said with no item here: the last one going changes neither.
        $preorder = $this->variant(quantity: 1, status: ProductVariant::PREORDER);
        $stock->writeOff($preorder->stockUnits()->sole(), ['reason' => 'Потеряна']);
        $unknown = $this->variant(quantity: 1, status: ProductVariant::UNKNOWN);
        $stock->sell($unknown->stockUnits()->sole());
        $this->assertSame([ProductVariant::PREORDER, ProductVariant::UNKNOWN], [$preorder->fresh()->stock_status, $unknown->fresh()->stock_status]);
    }

    public function test_items_that_arrive_are_in_stock_whatever_was_said_while_there_were_none(): void
    {
        $stock = app(StockUnits::class);

        // A purchase of a sold-out configuration.
        $soldOut = $this->variant(quantity: 1);
        $stock->sell($soldOut->stockUnits()->sole());
        $this->assertSame(ProductVariant::OUT_OF_STOCK, $soldOut->fresh()->stock_status);
        $stock->receive($soldOut->fresh(), 2, ['purchase_price' => 700]);
        $this->assertSame([2, ProductVariant::IN_STOCK], [$soldOut->fresh()->quantity, $soldOut->fresh()->stock_status]);

        // An item back in stock: a sale that did not happen.
        $unknown = $this->variant(quantity: 1, status: ProductVariant::UNKNOWN);
        $sale = $stock->sell($unknown->stockUnits()->sole());
        $this->assertSame(ProductVariant::UNKNOWN, $unknown->fresh()->stock_status);
        app(Sales::class)->cancel($sale);
        $this->assertSame([1, ProductVariant::IN_STOCK], [$unknown->fresh()->quantity, $unknown->fresh()->stock_status]);

        // A quantity raised by hand from nothing.
        $preorder = $this->variant(quantity: 0, status: ProductVariant::PREORDER);
        $preorder->update(['quantity' => 3]);
        $this->assertSame([3, 3, ProductVariant::IN_STOCK], [$preorder->fresh()->quantity, $preorder->stockUnits()->inStock()->count(),
            $preorder->fresh()->stock_status]);
    }

    public function test_a_quantity_lowered_to_zero_by_hand_says_out_of_stock_unless_the_same_save_chose_a_word(): void
    {
        $variant = $this->variant(quantity: 2);
        $variant->update(['quantity' => 0, 'name' => 'Black']);
        $this->assertSame(ProductVariant::OUT_OF_STOCK, $variant->fresh()->stock_status);
        // The object that was saved reads the new word, and still knows what its own save changed: a renamed
        // configuration is translated again by whoever asks it.
        $this->assertSame([ProductVariant::OUT_OF_STOCK, true], [$variant->stock_status, $variant->wasChanged('name')]);

        // The quantity and the word in one save: the word is the one chosen.
        $variant->update(['quantity' => 2, 'stock_status' => ProductVariant::PREORDER]);
        $this->assertSame([2, ProductVariant::PREORDER], [$variant->fresh()->quantity, $variant->fresh()->stock_status]);
        $variant->update(['quantity' => 0, 'stock_status' => ProductVariant::IN_STOCK]);
        $this->assertSame([0, ProductVariant::IN_STOCK], [$variant->fresh()->quantity, $variant->fresh()->stock_status]);

        // No crossing, no change: a word set by hand against the stock stays until the items cross zero again.
        $contradiction = $this->variant(quantity: 2, status: ProductVariant::OUT_OF_STOCK);
        app(StockUnits::class)->sell($contradiction->stockUnits()->orderBy('id')->first());
        $contradiction->fresh()->update(['quantity' => 3]);
        $this->assertSame([3, ProductVariant::OUT_OF_STOCK], [$contradiction->fresh()->quantity, $contradiction->fresh()->stock_status]);
    }

    public function test_a_new_configuration_with_items_and_no_word_is_in_stock_and_a_word_written_with_it_stays(): void
    {
        $product = $this->variant(quantity: 0)->product;
        $create = fn (int $quantity, ?string $status): ProductVariant => $product->variants()->create(['condition' => 'used', 'price' => 1000,
            'currency' => 'CZK', 'quantity' => $quantity, 'is_active' => true, ...($status === null ? [] : ['stock_status' => $status])]);

        $this->assertSame(ProductVariant::IN_STOCK, $create(2, ProductVariant::UNKNOWN)->fresh()->stock_status);
        // Written without a word, the column's own «уточнить» gives way to the items too.
        $this->assertSame(ProductVariant::IN_STOCK, $create(1, null)->fresh()->stock_status);
        $this->assertSame(ProductVariant::PREORDER, $create(2, ProductVariant::PREORDER)->fresh()->stock_status);
        $this->assertSame(ProductVariant::OUT_OF_STOCK, $create(1, ProductVariant::OUT_OF_STOCK)->fresh()->stock_status);
        // Nothing crossed zero for a new configuration without items: its word is left as written.
        $this->assertSame([ProductVariant::UNKNOWN, ProductVariant::IN_STOCK], [$create(0, null)->fresh()->stock_status,
            $create(0, ProductVariant::IN_STOCK)->fresh()->stock_status]);
    }

    public function test_the_open_product_form_shows_the_word_a_sale_or_a_purchase_on_its_page_moved(): void
    {
        $this->admin();
        $variant = $this->variant(quantity: 1);
        $page = Livewire::test(EditProduct::class, ['record' => $variant->product_id]);
        $key = array_key_first($page->get('data.variants'));

        // The page's own «Продажа» takes the last item.
        $page->mountAction('sellProduct')->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame([0, ProductVariant::OUT_OF_STOCK], [$variant->fresh()->quantity, $variant->fresh()->stock_status]);
        // The form shows it; otherwise its save would write the old word back as a word chosen.
        $this->assertSame([ProductVariant::OUT_OF_STOCK, 0], [$page->get("data.variants.$key.stock_status"), (int) $page->get("data.variants.$key.quantity")]);
        $page->call('save')->assertHasNoFormErrors();
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame([0, ProductVariant::OUT_OF_STOCK], [$variant->fresh()->quantity, $variant->fresh()->stock_status]);

        // Items that came, from the configuration's block.
        $purchase = TestAction::make('purchaseVariant')->schemaComponent('variants')->arguments(['item' => $key]);
        $page->callAction($purchase, data: ['quantity' => 2, 'purchase_price' => 650])->assertHasNoActionErrors();
        $this->assertSame([ProductVariant::IN_STOCK, ProductVariant::IN_STOCK, 2], [$variant->fresh()->stock_status,
            $page->get("data.variants.$key.stock_status"), (int) $page->get("data.variants.$key.quantity")]);

        // An action that did not move the word leaves the one chosen in the form and not saved yet.
        $page->set("data.variants.$key.stock_status", ProductVariant::PREORDER);
        $page->callAction(TestAction::make('sellVariant')->schemaComponent('variants')->arguments(['item' => $key]))->assertHasNoActionErrors();
        $this->assertSame([1, ProductVariant::PREORDER, ProductVariant::IN_STOCK], [(int) $page->get("data.variants.$key.quantity"),
            $page->get("data.variants.$key.stock_status"), $variant->fresh()->stock_status]);
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame([1, ProductVariant::PREORDER], [$variant->fresh()->quantity, $variant->fresh()->stock_status]);
    }

    public function test_a_quantity_saved_as_zero_in_the_form_says_out_of_stock_and_a_word_chosen_with_it_stays(): void
    {
        $this->admin();
        $variant = $this->variant(quantity: 1);
        $page = Livewire::test(EditProduct::class, ['record' => $variant->product_id]);
        $key = array_key_first($page->get('data.variants'));

        $page->set("data.variants.$key.quantity", 0)->call('save')->assertHasNoFormErrors();
        $this->assertSame([0, ProductVariant::OUT_OF_STOCK], [$variant->fresh()->quantity, $variant->fresh()->stock_status]);
        // The saved form reads the word the items moved, so the next save keeps it.
        $this->assertSame(ProductVariant::OUT_OF_STOCK, $page->get("data.variants.$key.stock_status"));
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame(ProductVariant::OUT_OF_STOCK, $variant->fresh()->stock_status);

        // «Предзаказ» chosen in the same save as the items that came is the word.
        $page->set("data.variants.$key.quantity", 2)->set("data.variants.$key.stock_status", ProductVariant::PREORDER)
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame([2, ProductVariant::PREORDER], [$variant->fresh()->quantity, $variant->fresh()->stock_status]);
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame(ProductVariant::PREORDER, $variant->fresh()->stock_status);
    }

    public function test_a_product_shown_without_units_on_purpose_says_out_of_stock_once_the_last_item_is_sold(): void
    {
        $variant = $this->variant(quantity: 1);
        $product = $variant->product;
        $this->get(route('products.show', $product))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('product.variants.0.stock_status', ProductVariant::IN_STOCK)->etc());

        app(StockUnits::class)->sell($variant->stockUnits()->sole());

        // Sold out, it is not on the site (decision of 2026-12-23); shown without units on purpose, it says so.
        $this->get(route('products.show', $product))->assertNotFound();
        $product->update(['show_sold_out' => true]);
        $this->get(route('products.show', $product))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('product.variants.0.stock_status', ProductVariant::OUT_OF_STOCK)
            ->where('product.variants.0.quantity', 0)->etc());
    }

    public function test_a_configuration_that_says_in_stock_with_no_item_says_out_of_stock_after_the_update(): void
    {
        $sold = $this->variant(quantity: 1);
        $inStock = $this->variant(quantity: 1);
        $saidNone = $this->variant(quantity: 1);
        $unknown = $this->variant(quantity: 0);
        $preorder = $this->variant(quantity: 0);
        // The state the rule did not exist for: words written past it, as a catalog of months ago has them.
        DB::table('stock_units')->where('product_variant_id', $sold->id)->update(['status' => StockUnit::SOLD]);
        foreach ([[$sold, 'in_stock'], [$inStock, 'in_stock'], [$saidNone, 'out_of_stock'], [$unknown, 'unknown'], [$preorder, 'preorder']] as [$variant, $word]) {
            DB::table('product_variants')->where('id', $variant->id)->update(['stock_status' => $word]);
        }
        $this->assertSame(['in_stock', 'in_stock', 'out_of_stock', 'unknown', 'preorder'], DB::table('product_variants')->orderBy('id')->pluck('stock_status')->all());

        (require database_path('migrations/2026_12_12_120000_in_stock_without_units_says_out_of_stock.php'))->up();

        $this->assertSame(ProductVariant::OUT_OF_STOCK, $sold->fresh()->stock_status);
        // What may have been stated stays: «нет» beside an item, «уточнить» and «предзаказ» without one.
        $this->assertSame([ProductVariant::IN_STOCK, ProductVariant::OUT_OF_STOCK, ProductVariant::UNKNOWN, ProductVariant::PREORDER], [
            $inStock->fresh()->stock_status, $saidNone->fresh()->stock_status, $unknown->fresh()->stock_status, $preorder->fresh()->stock_status]);
    }

    private function variant(int $quantity, string $status = ProductVariant::IN_STOCK): ProductVariant
    {
        $product = Product::query()->create(['title' => 'Samsung PM9A1 512 GB', 'category_id' => Category::query()->where('slug', 'laptops')->value('id'),
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);
        $variant = $product->variants()->create(['condition' => 'used', 'price' => 1000, 'currency' => 'CZK', 'quantity' => $quantity,
            'stock_status' => ProductVariant::IN_STOCK, 'is_default' => true, 'is_active' => true]);
        // A word set apart from the quantity moves nothing: the configuration says what it was told.
        if ($status !== ProductVariant::IN_STOCK) {
            $variant->update(['stock_status' => $status]);
        }

        return $variant;
    }

    private function admin(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }
}
