<?php

namespace Tests\Feature;

use App\Ai\Tools\WriteOffStock;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Purchases\Pages\ListPurchases;
use App\Filament\Resources\StockUnits\Pages\ListStockUnits;
use App\Filament\Resources\StockUnits\StockUnitResource;
use App\Filament\Widgets\Accounting\BooksStats;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\StockBooks;
use App\Services\Catalog\StockUnits;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-12: an item that left the stock without a sale is written off in one step, with why and when,
 * beside the sale wherever the sale stands. A quantity lowered by hand records a sale - money the shop never got.
 */
class WriteOffTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_write_off_says_when_and_why_and_the_books_count_it_apart_from_the_sales(): void
    {
        $this->travelTo('2026-12-12 12:00:00');
        $variant = $this->variant(quantity: 6, price: 1000);
        [$first, $second, $third, $fourth, $fifth, $sixth] = $variant->stockUnits()->orderBy('id')->get()->all();
        $first->update(['purchase_price' => 600, 'serial_number' => 'SN-1']);
        $second->update(['purchase_price' => 700]);
        $stock = app(StockUnits::class);

        // One item, with the reason and the day it happened.
        $this->assertSame(1, $stock->writeOff($first, ['reason' => '  Разбит экран ', 'at' => '2026-12-01']));
        $this->assertSame([StockUnit::WRITTEN_OFF, 'Разбит экран', '2026-12-01 00:00', null, null, null], [$first->status, $first->write_off_reason,
            $first->written_off_at->format('Y-m-d H:i'), $first->sold_at, $first->sold_price, $first->sale_id]);
        $this->assertSame([5, 0], [$variant->fresh()->quantity, Sale::query()->count()]);

        // Many at once; one that already left is passed by. No day given is now, and a day ahead is now too.
        $sold = $stock->sell($sixth, '950');
        $this->assertSame(1, $stock->writeOff([$second->fresh(), $sixth->fresh(), $first->fresh()], ['reason' => 'Потеряна', 'at' => '2027-01-01']));
        $this->assertSame([StockUnit::WRITTEN_OFF, 'Потеряна', '2026-12-12 12:00'], [$second->fresh()->status, $second->fresh()->write_off_reason,
            $second->fresh()->written_off_at->format('Y-m-d H:i')]);
        $this->assertSame([StockUnit::SOLD, $sold->id, 'Разбит экран'], [$sixth->fresh()->status, $sixth->fresh()->sale_id, $first->fresh()->write_off_reason]);

        // How many is known and which is not: the items nobody described go first, as when a quantity is lowered.
        $third->update(['note' => 'лучшее состояние']);
        $gone = $stock->writeOffSome(['variant_id' => $variant->id, 'quantity' => 2], ['reason' => 'Не найдена при пересчёте']);
        $this->assertSame([$fifth->id, $fourth->id], $gone->pluck('id')->all());
        $this->assertSame([1, [$third->id]], [$variant->fresh()->quantity, $variant->stockUnits()->inStock()->pluck('id')->all()]);
        // More than there is: nothing is written, and the refusal is about the quantity.
        try {
            $stock->writeOffSome(['variant_id' => $variant->id, 'quantity' => 2]);
            $this->fail('More items were written off than there are.');
        } catch (ValidationException $exception) {
            $this->assertSame(['quantity'], array_keys($exception->errors()));
        }
        $this->assertSame(StockUnit::IN_STOCK, $third->fresh()->status);

        // The books of the period: what was paid for the items written off, apart from the sales and their profit.
        $books = app(StockBooks::class)->summary(now()->subDays(30), now());
        $this->assertSame([4, 1300.0, 2, 1, 950.0, 0.0], [$books['written_off_count'], $books['written_off'], $books['written_off_unpriced'],
            $books['sold_count'], $books['sold'], $books['profit']]);
        // A period before any of it happened counts none.
        $this->assertSame(0, app(StockBooks::class)->summary(now()->subDays(60), now()->subDays(20))['written_off_count']);

        // Back in stock, the write-off is forgotten.
        $stock->restore($first);
        $this->assertSame([StockUnit::IN_STOCK, null, null, 2], [$first->fresh()->status, $first->fresh()->written_off_at, $first->fresh()->write_off_reason,
            $variant->fresh()->quantity]);

        // A described item whose product is deleted leaves the catalog without a sale, and says so.
        $variant->product->delete();
        $this->assertSame([StockUnit::WRITTEN_OFF, 'Товар удалён из каталога', null], [$first->fresh()->status, $first->fresh()->write_off_reason,
            $first->fresh()->product_variant_id]);
    }

    public function test_a_write_off_stands_beside_the_sale_on_the_products_page(): void
    {
        $this->admin();
        $this->travelTo('2026-12-12 12:00:00');
        $variant = $this->variant(quantity: 5, price: 1000);
        [$first, $second, $third, $fourth, $fifth] = $variant->stockUnits()->orderBy('id')->get()->all();
        $first->update(['purchase_price' => 600]);

        $page = Livewire::test(EditProduct::class, ['record' => $variant->product_id]);
        $key = array_key_first($page->get('data.variants'));
        $rows = fn (): array => $page->get("data.variants.$key.stock_units");
        $rowOf = fn (StockUnit $unit): string => (string) collect($rows())->search(fn (array $row): bool => ($row['id'] ?? null) === $unit->id);
        $block = TestAction::make('writeOffVariant')->schemaComponent('variants')->arguments(['item' => $key]);
        $row = fn (string $item): TestAction => TestAction::make('writeOffUnit')->schemaComponent("variants.$key.stock_units")->arguments(['item' => $item]);
        $page->assertActionVisible($block)->assertActionVisible($row($rowOf($first)));

        // What is typed into a row and not saved yet is written before the item leaves, as before a sale.
        $page->set("data.variants.$key.stock_units.".$rowOf($second).'.purchase_price', '650');
        $page->callAction($row($rowOf($second)), data: ['reason' => 'Сломана', 'at' => '2026-12-10'])->assertHasNoActionErrors();
        $this->assertSame([StockUnit::WRITTEN_OFF, 'Сломана', '2026-12-10', '650.00'], [$second->fresh()->status, $second->fresh()->write_off_reason,
            $second->fresh()->written_off_at->toDateString(), $second->fresh()->purchase_price]);
        // The open form follows: the row is gone, the quantity is the number of rows.
        $this->assertSame([[$first->id, $third->id, $fourth->id, $fifth->id], 4], [array_values(array_column($rows(), 'id')), (int) $page->get("data.variants.$key.quantity")]);

        // From the block: how many, the very item when it matters, and the rest by the stock's own choice.
        $page->callAction($block, data: ['quantity' => 2, 'unit_ids' => [$first->id], 'reason' => 'Не найдена при пересчёте'])->assertHasNoActionErrors();
        $this->assertSame([[StockUnit::WRITTEN_OFF, 'Не найдена при пересчёте', '2026-12-12'], StockUnit::WRITTEN_OFF, StockUnit::IN_STOCK], [
            [$first->fresh()->status, $first->fresh()->write_off_reason, $first->fresh()->written_off_at->toDateString()],
            $fifth->fresh()->status, $third->fresh()->status]);
        $this->assertSame([[$third->id, $fourth->id], 2, 2], [array_values(array_column($rows(), 'id')), (int) $page->get("data.variants.$key.quantity"), $variant->fresh()->quantity]);
        // Saving the form afterwards neither fails nor brings the items back.
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame([2, 3, 0], [$variant->fresh()->quantity, StockUnit::query()->where('status', StockUnit::WRITTEN_OFF)->count(), Sale::query()->count()]);

        // More than there is in stock is refused under the quantity, and nothing leaves.
        $page->callAction($block, data: ['quantity' => 3, 'reason' => 'Потеряна'])->assertHasActionErrors(['quantity']);
        $page->unmountAction();
        $this->assertSame(2, $variant->fresh()->quantity);

        // Neither a row not saved yet nor a configuration with nothing in stock has anything to write off.
        $page->callAction(TestAction::make('add')->schemaComponent("variants.$key.stock_units"));
        $page->assertActionHidden($row((string) array_key_last($rows())));
        $empty = $this->variant(quantity: 0);
        $page = Livewire::test(EditProduct::class, ['record' => $empty->product_id]);
        $page->assertActionHidden(TestAction::make('writeOffVariant')->schemaComponent('variants')->arguments(['item' => array_key_first($page->get('data.variants'))]));
    }

    public function test_the_lists_of_the_stock_write_off_one_item_or_the_ones_ticked_and_say_why(): void
    {
        $this->admin();
        $this->travelTo('2026-12-12 12:00:00');
        $variant = $this->variant(quantity: 4, price: 1000);
        [$first, $second, $third, $fourth] = $variant->stockUnits()->orderBy('id')->get()->all();
        $first->update(['purchase_price' => 600]);
        // Nothing written off in the period: the books do not show an empty figure.
        Livewire::test(BooksStats::class)->assertOk()->assertSee('Прибыль за период')->assertDontSee('Списано за период');

        $list = Livewire::test(ListStockUnits::class);
        $list->assertActionVisible(TestAction::make('writeOff')->table($first))
            ->callAction(TestAction::make('writeOff')->table($first), data: ['reason' => 'Ушла на запчасти', 'at' => '2026-12-11'])->assertHasNoActionErrors();
        $this->assertSame([StockUnit::WRITTEN_OFF, 'Ушла на запчасти', '2026-12-11', 3], [$first->fresh()->status, $first->fresh()->write_off_reason,
            $first->fresh()->written_off_at->toDateString(), $variant->fresh()->quantity]);
        // The item left the tab of what is in stock; among all of them it has nothing more to write off.
        $list->assertCanNotSeeTableRecords([$first])->set('activeTab', 'all')->assertActionHidden(TestAction::make('writeOff')->table($first));

        // The ones ticked, in one step; the item sold meanwhile is passed by.
        app(StockUnits::class)->sell($fourth, '900');
        Livewire::test(ListPurchases::class)->callTableBulkAction('writeOffUnits', [$second, $third, $fourth], data: ['reason' => 'Потеряна'])
            ->assertHasNoTableBulkActionErrors();
        $this->assertSame([[StockUnit::WRITTEN_OFF, 'Потеряна'], [StockUnit::WRITTEN_OFF, 'Потеряна'], [StockUnit::SOLD, null], 0], [
            [$second->fresh()->status, $second->fresh()->write_off_reason], [$third->fresh()->status, $third->fresh()->write_off_reason],
            [$fourth->fresh()->status, $fourth->fresh()->write_off_reason], $variant->fresh()->quantity]);

        // The lists say when and why under the state, and the unit's own window corrects both.
        $this->assertSame(['11.12.2026 · Ушла на запчасти', '12.12.2026 · Потеряна', null], [StockUnitResource::writeOffOf($first->fresh()),
            StockUnitResource::writeOffOf($second->fresh()), StockUnitResource::writeOffOf($fourth->fresh())]);
        $list = Livewire::test(ListStockUnits::class)->set('activeTab', 'written_off')->assertCanSeeTableRecords([$first, $second, $third])
            ->assertCanNotSeeTableRecords([$fourth]);
        $list->callAction(TestAction::make('edit')->table($second), ['write_off_reason' => 'Украдена', 'written_off_at' => '2026-12-05 10:00:00'])->assertHasNoFormErrors();
        $this->assertSame(['Украдена', '2026-12-05'], [$second->fresh()->write_off_reason, $second->fresh()->written_off_at->toDateString()]);

        // The books of the period count what was paid for the items written off.
        Livewire::test(BooksStats::class)->assertSee('Списано за период')->assertSee('600 CZK')
            ->assertSee('Единиц: 3 · закупка списанного, в прибыль не входит · без цены закупки: 2');
        // A period before any of it happened has nothing to show.
        Livewire::test(BooksStats::class, ['pageFilters' => ['period' => 'custom', 'from' => '2026-10-01', 'until' => '2026-10-31']])->assertDontSee('Списано за период');

        // «Вернуть в наличие» undoes a write-off, as it undoes a sale.
        $list->callAction(TestAction::make('restore')->table($first));
        $this->assertSame([StockUnit::IN_STOCK, null, null, 1], [$first->fresh()->status, $first->fresh()->write_off_reason, $first->fresh()->written_off_at,
            $variant->fresh()->quantity]);
    }

    public function test_the_chat_writes_items_off_by_what_was_named_and_asks_when_it_cannot_tell(): void
    {
        $this->travelTo('2026-12-12 12:00:00');
        $variant = $this->variant(quantity: 4, price: 1000);
        $variant->update(['sku' => 'PM9A1-512']);
        [$first, $second, $third, $fourth] = $variant->stockUnits()->orderBy('id')->get()->all();
        $first->update(['purchase_price' => 600, 'serial_number' => 'S4EWNX0R']);
        $tool = fn (array $input): array => json_decode((string) (new WriteOffStock($this->update()))->handle(new Request($input)), true, flags: JSON_THROW_ON_ERROR);

        // A unit by its serial number, with the reason as it was said.
        $answer = $tool(['items' => [['ref' => 's4ewnx0r']], 'reason' => 'разбит экран', 'written_off_at' => '2026-12-10']);
        $this->assertSame([true, 1, 'разбит экран', 600, 0, [['unit' => $first->code, 'product' => 'Samsung PM9A1 512 GB', 'serial_number' => 'S4EWNX0R', 'purchase_price' => 600]]],
            [$answer['ok'], $answer['written_off'], $answer['reason'], $answer['purchase_total'], $answer['without_purchase_price'], $answer['units']]);
        $this->assertSame([['product_id' => $variant->product_id, 'title' => 'Samsung PM9A1 512 GB', 'in_stock' => 3, 'on_sale' => true,
            'shown_on_site' => true, 'not_shown_reason' => null]], $answer['left']);
        $this->assertSame([StockUnit::WRITTEN_OFF, '2026-12-10'], [$first->fresh()->status, $first->fresh()->written_off_at->toDateString()]);
        $this->assertDatabaseHas('ai_operations', ['tool' => 'WriteOffStock', 'action' => 'write_off', 'status' => 'completed']);

        // How many of a product, and not which: no purchase price is known of them, and the answer says so.
        $answer = $tool(['items' => [['ref' => 'PM9A1-512', 'quantity' => 2]], 'reason' => 'не нашли при пересчёте']);
        $this->assertSame([true, 2, null, 2, 1], [$answer['ok'], $answer['written_off'], $answer['purchase_total'], $answer['without_purchase_price'], $variant->fresh()->quantity]);
        $this->assertSame([[$fourth->id, $third->id], 0], [StockUnit::query()->where('write_off_reason', 'не нашли при пересчёте')->orderByDesc('id')->pluck('id')->all(), Sale::query()->count()]);

        // More than there is, a unit that already left, a name that names nothing: nothing is written, and the tool says what it found.
        foreach ([[['ref' => 'product:'.$variant->product_id, 'quantity' => 2]], [['ref' => $first->code]], [['ref' => 'нет такого']]] as $items) {
            $answer = $tool(['items' => $items, 'reason' => 'потеряны']);
            $this->assertSame([false, false], [$answer['ok'], $answer['written_off']]);
            $this->assertContains($answer['problems'][0]['reason'], ['not_in_stock', 'not_found']);
        }
        $this->assertSame([1, StockUnit::IN_STOCK], [$variant->fresh()->quantity, $second->fresh()->status]);

        // What was said later is a plain change of the unit, and back in stock the write-off is forgotten.
        $operator = app(DatabaseOperatorService::class);
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'stock_units', 'selection' => ['ids' => [$first->id]],
            'values' => ['write_off_reason' => 'залит водой', 'written_off_at' => '2026-12-09']]]));
        $this->assertSame(['залит водой', '2026-12-09'], [$first->fresh()->write_off_reason, $first->fresh()->written_off_at->toDateString()]);
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'stock_units', 'selection' => ['ids' => [$first->id]], 'values' => ['status' => 'in_stock']]]));
        $this->assertSame([StockUnit::IN_STOCK, null, null, 2], [$first->fresh()->status, $first->fresh()->write_off_reason, $first->fresh()->written_off_at, $variant->fresh()->quantity]);
        // Written off through the plain change too, the unit gets its day by itself.
        $operator->execute($operator->prepare([['action' => 'update', 'table' => 'stock_units', 'selection' => ['ids' => [$second->id]],
            'values' => ['status' => 'written_off', 'write_off_reason' => 'сгорел']]]));
        $this->assertSame(['сгорел', '2026-12-12'], [$second->fresh()->write_off_reason, $second->fresh()->written_off_at->toDateString()]);
    }

    /** Decision of 2026-12-30: the rule stands where a write-off is written, so no window, tool or plain change goes round it. */
    public function test_nothing_is_written_off_without_a_reason_whichever_way_it_is_asked(): void
    {
        $this->admin();
        $this->travelTo('2026-12-30 12:00:00');
        $variant = $this->variant(quantity: 3);
        [$first, $second, $third] = $variant->stockUnits()->orderBy('id')->get()->all();
        $stock = app(StockUnits::class);
        foreach ([
            'reason' => fn () => $stock->writeOff([$first, $second], ['reason' => '  ']),
            'reason ' => fn () => $stock->writeOffSome(['variant_id' => $variant->id, 'quantity' => 2]),
            'write_off_reason' => fn () => $first->fresh()->update(['status' => StockUnit::WRITTEN_OFF]),
        ] as $field => $written) {
            try {
                $written();
                $this->fail('An item was written off without a reason.');
            } catch (ValidationException $exception) {
                $this->assertSame([trim($field) => ['Укажите причину списания: без неё штука остаётся в наличии.']], $exception->errors());
            }
        }

        // The windows: of a row, of the ones ticked, of the product's page.
        $list = Livewire::test(ListStockUnits::class);
        $list->callAction(TestAction::make('writeOff')->table($first), data: ['reason' => ' '])->assertHasActionErrors(['reason']);
        $list->unmountAction();
        Livewire::test(ListPurchases::class)->callTableBulkAction('writeOffUnits', [$first, $second])->assertHasTableBulkActionErrors(['reason']);
        $page = Livewire::test(EditProduct::class, ['record' => $variant->product_id]);
        $key = array_key_first($page->get('data.variants'));
        $page->callAction(TestAction::make('writeOffVariant')->schemaComponent('variants')->arguments(['item' => $key]), data: ['quantity' => 1])
            ->assertHasActionErrors(['reason']);
        $page->unmountAction();
        $page->callAction(TestAction::make('writeOffUnit')->schemaComponent("variants.$key.stock_units")
            ->arguments(['item' => array_key_first($page->get("data.variants.$key.stock_units"))]))->assertHasActionErrors(['reason']);

        // The chat: its own tool says what is missing, so the person is asked; the plain change of a row is refused too.
        $answer = json_decode((string) (new WriteOffStock($this->update()))->handle(new Request(['items' => [['ref' => $first->code]]])), true);
        $this->assertSame([false, false, 'no_reason'], [$answer['ok'], $answer['written_off'], $answer['problems'][0]['reason']]);
        $this->assertStringContainsString('Укажите причину списания', $answer['problems'][0]['hint']);
        $operator = app(DatabaseOperatorService::class);
        $change = fn (StockUnit $unit, array $values) => $operator->execute($operator->prepare([['action' => 'update', 'table' => 'stock_units',
            'selection' => ['ids' => [$unit->id]], 'values' => $values]]));
        $this->assertThrows(fn () => $change($first, ['status' => 'written_off']), ValidationException::class);
        $this->assertSame([3, 3], [$variant->fresh()->quantity, $variant->stockUnits()->inStock()->count()]);

        // A reason once given is not taken away again.
        $stock->writeOff($first, ['reason' => 'Сломана']);
        $this->assertThrows(fn () => $change($first, ['write_off_reason' => null]), ValidationException::class);
        $written = Livewire::test(ListStockUnits::class)->set('activeTab', 'written_off');
        $written->callAction(TestAction::make('edit')->table($first), ['write_off_reason' => ''])->assertHasActionErrors(['write_off_reason']);
        $this->assertSame('Сломана', $first->fresh()->write_off_reason);

        // A write-off older than the rule stays without one, and the rest of it is still corrected.
        StockUnit::query()->whereKey($third->id)->toBase()->update(['status' => StockUnit::WRITTEN_OFF, 'written_off_at' => '2026-12-01 10:00:00']);
        $written = Livewire::test(ListStockUnits::class)->set('activeTab', 'written_off');
        $written->callAction(TestAction::make('edit')->table($third), ['note' => 'коробка 3'])->assertHasNoActionErrors();
        $this->assertSame(['коробка 3', null, StockUnit::WRITTEN_OFF], [$third->fresh()->note, $third->fresh()->write_off_reason, $third->fresh()->status]);
    }

    private function variant(int $quantity, int $price = 1000): ProductVariant
    {
        $product = Product::query()->create(['title' => 'Samsung PM9A1 512 GB', 'category_id' => Category::query()->where('slug', 'laptops')->value('id'),
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);

        return $product->variants()->create(['condition' => 'used', 'price' => $price, 'currency' => 'CZK', 'quantity' => $quantity,
            'stock_status' => 'in_stock', 'is_default' => true, 'is_active' => true]);
    }

    private function update(): TelegramUpdate
    {
        static $number = 880000;

        return TelegramUpdate::query()->create(['update_id' => ++$number, 'telegram_user_id' => '7', 'chat_id' => '7',
            'text' => 'спиши U-000123, разбит экран', 'payload' => [], 'status' => 'processing']);
    }

    private function admin(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }
}
