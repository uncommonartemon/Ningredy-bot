<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Callout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-12: a product that waits for a decision is marked, with a line about what is to be decided,
 * and stands in a list of its own until the mark is taken off - a reminder for whoever counted the stock and found
 * two items where the books say four. The mark belongs to the admin alone.
 */
class ProductAttentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_note_sets_the_mark_and_the_mark_taken_off_takes_its_note_along(): void
    {
        $this->travelTo('2026-12-12 10:00:00');
        $product = $this->product();
        $this->assertSame([null, null, 0], [$product->fresh()->attention_at, $product->fresh()->attention_note, Product::query()->awaitingDecision()->count()]);

        $product->markForAttention('  по системе 4 шт., нашёл 2  ');
        $this->assertSame(['2026-12-12 10:00:00', 'по системе 4 шт., нашёл 2'],
            [$product->fresh()->attention_at->toDateTimeString(), $product->fresh()->attention_note]);
        $this->assertSame([$product->id], Product::query()->awaitingDecision()->pluck('id')->all());

        // A changed note is the same wait: the product keeps the day it was marked.
        $this->travelTo('2026-12-14 09:00:00');
        $product->markForAttention('нашёл 3');
        $this->assertSame(['2026-12-12', 'нашёл 3'], [$product->fresh()->attention_at->toDateString(), $product->fresh()->attention_note]);

        $product->clearAttention();
        $this->assertSame([null, null], [$product->fresh()->attention_at, $product->fresh()->attention_note]);

        // The rule is the product's own, whoever writes: a note alone marks it, an empty note is no note and
        // leaves the mark, and a note written together with the mark's removal goes with the mark.
        $product->update(['attention_note' => 'цена?']);
        $this->assertSame(['2026-12-14', 'цена?'], [$product->fresh()->attention_at->toDateString(), $product->fresh()->attention_note]);
        $product->update(['attention_note' => '   ']);
        $this->assertSame([true, null], [$product->fresh()->attention_at !== null, $product->fresh()->attention_note]);
        $product->update(['attention_at' => null, 'attention_note' => 'забытое']);
        $this->assertSame([null, null], [$product->fresh()->attention_at, $product->fresh()->attention_note]);

        // A mark without a word is a mark too.
        $product->markForAttention();
        $this->assertSame([true, null], [$product->fresh()->attention_at !== null, $product->fresh()->attention_note]);
    }

    public function test_the_list_marks_a_product_and_keeps_those_that_wait_under_a_tab_of_their_own(): void
    {
        $this->admin();
        $this->travelTo('2026-12-12 10:00:00');
        [$counted, $priced, $plain] = [$this->product('Samsung PM9A1 512 GB'), $this->product('Lenovo ThinkPad T14'), $this->product('Kingston A400')];
        $tab = fn ($list) => $list->instance()->getTabs()['attention'];

        $list = Livewire::test(ListProducts::class);
        // Nothing waits: no tab to open, no number on the menu's line.
        $this->assertFalse($tab($list)->isVisible());
        $this->assertNull(ProductResource::getNavigationBadge());
        $list->assertTableActionVisible('markAttention', $counted)->assertTableActionHidden('clearAttention', $counted);

        $list->callTableAction('markAttention', $counted, ['note' => 'по системе 4 шт., нашёл 2'])->assertHasNoTableActionErrors();
        $this->assertSame('по системе 4 шт., нашёл 2', $counted->fresh()->attention_note);
        $this->assertSame([true, 1, '1', 'warning'],
            [$tab($list)->isVisible(), (int) $tab($list)->getBadge(), ProductResource::getNavigationBadge(), ProductResource::getNavigationBadgeColor()]);
        // The row says so under the product's name, in every tab.
        $list->assertSee('Ждёт решения с 12.12.2026: по системе 4 шт., нашёл 2');
        $list->set('activeTab', 'attention')->assertCanSeeTableRecords([$counted])->assertCanNotSeeTableRecords([$priced, $plain]);

        // The same button on a product marked already changes its note; the note it has is in the field.
        $list->assertTableActionVisible('clearAttention', $counted)
            ->mountTableAction('markAttention', $counted)->assertTableActionDataSet(['note' => 'по системе 4 шт., нашёл 2'])
            ->setTableActionData(['note' => 'нашёл 3, одна у мастера'])->callMountedTableAction()->assertHasNoTableActionErrors();
        $this->assertSame(['2026-12-12', 'нашёл 3, одна у мастера'], [$counted->fresh()->attention_at->toDateString(), $counted->fresh()->attention_note]);

        // A selection is marked with one note; a product with a note of its own keeps it.
        $list->set('activeTab', 'all')->callTableBulkAction('markAttention', [$counted, $priced, $plain], data: ['note' => 'пересчитать'])
            ->assertHasNoTableBulkActionErrors();
        $this->assertSame(['нашёл 3, одна у мастера', 'пересчитать', 'пересчитать'],
            [$counted->fresh()->attention_note, $priced->fresh()->attention_note, $plain->fresh()->attention_note]);
        $this->assertSame('3', ProductResource::getNavigationBadge());

        // Decided: the window names the note that goes, and the product leaves the tab.
        $clear = $list->instance()->getTable()->getAction('clearAttention')->record($counted->fresh());
        $this->assertStringContainsString('нашёл 3, одна у мастера', (string) $clear->getModalDescription());
        $list->set('activeTab', 'attention')->callTableAction('clearAttention', $counted);
        $this->assertSame([null, null], [$counted->fresh()->attention_at, $counted->fresh()->attention_note]);
        $list->assertCanNotSeeTableRecords([$counted])->assertCanSeeTableRecords([$priced, $plain]);

        $list->callTableBulkAction('clearAttention', [$priced, $plain]);
        $this->assertSame(0, Product::query()->awaitingDecision()->count());
        $this->assertNull(ProductResource::getNavigationBadge());
        // The tab stays for whoever took the last mark off, and is gone for the next visit.
        $this->assertTrue($tab($list)->isVisible());
        $this->assertFalse($tab(Livewire::test(ListProducts::class))->isVisible());
    }

    public function test_the_products_page_says_what_it_waits_for_and_its_form_saves_as_before(): void
    {
        $this->admin();
        $this->travelTo('2026-12-12 10:00:00');
        $product = $this->product();
        $plate = fn ($page): ?Callout => $page->instance()->getSchema('form')->getComponent('attentionPlate', withHidden: true);
        $inPlate = fn (string $name): TestAction => TestAction::make($name)->schemaComponent('attentionPlate');

        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        $this->assertFalse($plate($page)->isVisible());
        $page->assertActionVisible('markAttention');

        // Marked from the page's own button while the form is being typed: the form goes on and saves.
        $page->fillForm(['model' => 'MZ-VL2512']);
        $page->callAction('markAttention', ['note' => 'по системе 4 шт., нашёл 2'])->assertHasNoActionErrors();
        $this->assertSame('по системе 4 шт., нашёл 2', $product->fresh()->attention_note);
        $this->assertSame([true, 'Ждёт решения с 12.12.2026', 'по системе 4 шт., нашёл 2'],
            [$plate($page)->isVisible(), $plate($page)->getHeading(), $plate($page)->getDescription()]);
        // The plate is where a marked product's note is changed and its mark taken off; the button above is for one not marked.
        $page->assertActionHidden('markAttention')->assertActionVisible($inPlate('markAttention'))->assertActionVisible($inPlate('clearAttention'));
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame(['MZ-VL2512', 'по системе 4 шт., нашёл 2'], [$product->fresh()->model, $product->fresh()->attention_note]);

        // A mark changed elsewhere - the list, the chat - does not cost an open form its save either.
        $page->fillForm(['model' => 'MZ-VL2512HCJQ']);
        Product::query()->findOrFail($product->id)->markForAttention('нашёл 3');
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame(['MZ-VL2512HCJQ', 'нашёл 3'], [$product->fresh()->model, $product->fresh()->attention_note]);
        // What the form does write is still guarded: a name changed elsewhere stops the save.
        Product::query()->findOrFail($product->id)->update(['title' => 'Samsung PM9A1 1 TB']);
        $page->fillForm(['model' => 'other'])->call('save')->assertHasFormErrors(['title']);

        $page = Livewire::test(EditProduct::class, ['record' => $product->id]);
        $page->callAction($inPlate('markAttention'), ['note' => 'одна у мастера'])->assertHasNoActionErrors();
        $this->assertSame('одна у мастера', $product->fresh()->attention_note);
        $page->callAction($inPlate('clearAttention'));
        $this->assertSame([null, null], [$product->fresh()->attention_at, $product->fresh()->attention_note]);
        $this->assertFalse($plate($page)->isVisible());
        $page->assertActionVisible('markAttention');

        // The page that only shows the product carries the same plate.
        $product->markForAttention('цена?');
        $view = Livewire::test(ViewProduct::class, ['record' => $product->id]);
        $view->assertSee('Ждёт решения с 12.12.2026')->assertSee('цена?');
    }

    public function test_the_chat_marks_a_product_and_the_storefront_never_shows_the_mark(): void
    {
        $this->travelTo('2026-12-12 10:00:00');
        $product = $this->product();
        $other = $this->product('Lenovo ThinkPad T14');
        $operator = app(DatabaseOperatorService::class);
        $update = fn (array $values) => $operator->execute($operator->prepare([['action' => 'update', 'table' => 'products',
            'selection' => ['ids' => [$product->id]], 'values' => $values]]));

        $update(['attention_note' => 'по системе 4 шт., нашёл 2']);
        $this->assertSame(['2026-12-12', 'по системе 4 шт., нашёл 2'], [$product->fresh()->attention_at->toDateString(), $product->fresh()->attention_note]);

        // «Что ждёт моего решения»: the products with the mark, each with its note.
        $waiting = $operator->query('products', ['filters' => [['column' => 'attention_at', 'operator' => 'not_null']]], ['id', 'attention_note']);
        $this->assertSame([[$product->id, 'по системе 4 шт., нашёл 2']], array_map(fn (array $row): array => [$row['id'], $row['attention_note']], $waiting['rows']));
        $this->assertNotContains($other->id, array_column($waiting['rows'], 'id'));

        // The storefront reads none of it.
        $this->get(route('products.show', $product))->assertOk()->assertDontSee('нашёл 2')->assertDontSee('attention');

        $update(['attention_at' => null]);
        $this->assertSame([null, null], [$product->fresh()->attention_at, $product->fresh()->attention_note]);
    }

    private function product(string $title = 'Samsung PM9A1 512 GB'): Product
    {
        $product = Product::query()->create(['title' => $title, 'category_id' => Category::query()->where('slug', 'laptops')->value('id'),
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);
        $product->variants()->create(['condition' => 'used', 'price' => 1000, 'currency' => 'CZK', 'quantity' => 1,
            'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true]);

        return $product;
    }

    private function admin(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }
}
