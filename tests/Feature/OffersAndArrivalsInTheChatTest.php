<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\OfferUnits;
use App\Ai\Tools\ReceiveStock;
use App\Ai\Tools\SearchCatalog;
use App\Ai\Tools\UpdateVariant;
use App\Models\AiOperation;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockUnit;
use App\Models\Supplier;
use App\Models\TelegramUpdate;
use App\Services\Catalog\StockBooks;
use App\Services\Catalog\StockUnits;
use App\Services\DatabaseOperator\DatabaseOperatorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

/**
 * What an admin does with items in one step, the chat does in one call too: items sold otherwise (`OfferUnits`, the
 * window «Цена и состояние», decision of 2026-12-13) and items that came (`ReceiveStock`, «Новая закупка», decision of
 * 2026-12-12). A message is written whole or not at all, and what cannot be told is asked about.
 */
class OffersAndArrivalsInTheChatTest extends TestCase
{
    use RefreshDatabase;

    private int $updates = 0;

    public function test_items_named_by_their_numbers_become_an_offer_of_their_own_and_the_books_follow(): void
    {
        $source = $this->variant(quantity: 3, price: 1000, extra: ['sku' => 'T14-G4']);
        [$first, $second, $third] = $source->stockUnits()->orderBy('id')->get()->all();
        $first->update(['purchase_price' => 600]);
        $second->update(['purchase_price' => 650]);

        // Two refs of one configuration are one step: one offer of two items, not two offers.
        $answer = $this->offerUnits(['items' => [['ref' => $first->code], ['ref' => strtolower($second->code)]], 'condition' => 'used', 'price' => 900]);

        $copy = $source->product->variants()->where('condition', 'used')->sole();
        $this->assertTrue($answer['ok']);
        $this->assertSame([[
            'product_id' => $source->product_id, 'product' => 'Lenovo ThinkPad T14', 'outcome' => 'own_offer', 'moved' => 2,
            'offer' => ['ref' => 'variant:'.$copy->id, 'condition' => 'used', 'price' => 900, 'currency' => 'CZK', 'in_stock' => 2],
            'left' => ['ref' => 'variant:'.$source->id, 'condition' => 'new', 'price' => 1000, 'currency' => 'CZK', 'in_stock' => 1, 'removed' => false],
            'on_sale' => true, 'shown_on_site' => true, 'not_shown_reason' => null,
        ]], $answer['offers']);
        // The very items named moved, each with its number and purchase; the one not named stayed.
        $this->assertSame([[$first->id, $second->id], [$third->id]], [$copy->stockUnits()->orderBy('id')->pluck('id')->all(), $source->stockUnits()->pluck('id')->all()]);
        $this->assertSame([$first->code, '600.00'], [$first->fresh()->code, $first->fresh()->purchase_price]);
        // The books: the same items, the shelf priced by their offers now; the storefront offers both, the cheapest first.
        $books = app(StockBooks::class)->summary();
        $this->assertSame([3, 1250.0, 2800.0], [$books['in_stock'], $books['invested'], $books['shelf_value']]);
        $this->assertSame([[$copy->id, 'used', '900.00', 2], [$source->id, 'new', '1000.00', 1]], $this->storefront($source->product));
        $this->assertOperation($answer, 'OfferUnits', 'offer_units');
    }

    public function test_items_join_the_offer_that_is_there_and_all_of_them_change_the_configuration_itself(): void
    {
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        $source = $this->variant(quantity: 3, price: 1000, extra: ['sku' => 'T14-G4', 'group_prices' => [$group->id => 950]]);
        $sibling = $this->variant($source->product, quantity: 1, price: 700, condition: 'used', extra: ['sku' => 'T14-G4']);

        // How many of a configuration, not which: the items nobody described go, and join the offer that is there.
        $answer = $this->offerUnits(['items' => [['ref' => 'variant:'.$source->id, 'quantity' => 2]], 'condition' => 'used', 'price' => '700.00']);
        $this->assertSame(['joined_offer', 2, ['ref' => 'variant:'.$sibling->id, 'condition' => 'used', 'price' => 700, 'currency' => 'CZK', 'in_stock' => 3],
            ['ref' => 'variant:'.$source->id, 'condition' => 'new', 'price' => 1000, 'currency' => 'CZK', 'in_stock' => 1, 'removed' => false]],
            [$answer['offers'][0]['outcome'], $answer['offers'][0]['moved'], $answer['offers'][0]['offer'], $answer['offers'][0]['left']]);
        $this->assertSame([[$sibling->id, 'used', '700.00', 3], [$source->id, 'new', '1000.00', 1]], $this->storefront($source->product));
        // The items left the configuration whose group's price was for the dearer offer: nothing of it was lost.
        $this->assertArrayNotHasKey('group_prices_dropped', $answer['offers'][0]);

        // All the items of a configuration: the configuration itself changes. The group's price belonged to the old
        // price and goes, as in the window of the product's page: the group would pay more than everybody else. The
        // answer names the group, so the person hears it.
        $alone = $this->variant($this->product('Samsung PM9A1 512 GB'), quantity: 2, price: 1500, extra: ['group_prices' => [$group->id => 1400]]);
        $answer = $this->offerUnits(['items' => [['ref' => 'product:'.$alone->product_id, 'quantity' => 2]], 'price' => 1200]);
        $this->assertSame(['configuration_changed', 2, ['ref' => 'variant:'.$alone->id, 'condition' => 'new', 'price' => 1200, 'currency' => 'CZK', 'in_stock' => 2], null, ['Wholesale']],
            [$answer['offers'][0]['outcome'], $answer['offers'][0]['moved'], $answer['offers'][0]['offer'], $answer['offers'][0]['left'], $answer['offers'][0]['group_prices_dropped']]);
        $this->assertSame([1, 0, '1200.00'], [$alone->product->variants()->count(), $alone->groupPrices()->count(), $alone->fresh()->price]);
        $this->assertSame(['in_stock' => 6, 'shelf_value' => 700.0 * 3 + 1000.0 + 1200.0 * 2],
            array_intersect_key(app(StockBooks::class)->summary(), ['in_stock' => true, 'shelf_value' => true]));
        $this->assertSame(2, AiOperation::query()->where('tool', 'OfferUnits')->where('status', 'completed')->count());
    }

    public function test_one_message_about_two_configurations_is_one_step_and_an_offer_already_so_stays(): void
    {
        $laptop = $this->variant(quantity: 3, price: 1000);
        $drive = $this->variant($this->product('Samsung PM9A1 512 GB'), quantity: 2, price: 500, condition: 'used');
        $already = $this->variant($this->product('Kingston KC3000 1 TB'), quantity: 1, price: 450, condition: 'used');
        [$laptopUnit, $driveUnit, $alreadyUnit] = [$laptop->stockUnits()->first(), $drive->stockUnits()->first(), $already->stockUnits()->first()];

        $answer = $this->offerUnits(['items' => [['ref' => $laptopUnit->code], ['ref' => 'unit:'.$driveUnit->code], ['ref' => $alreadyUnit->code]],
            'condition' => 'used', 'price' => 450]);

        $this->assertTrue($answer['ok']);
        $this->assertSame([[$laptop->product_id, 'own_offer', 1], [$drive->product_id, 'own_offer', 1], [$already->product_id, 'already_so', 0]],
            array_map(fn (array $offer): array => [$offer['product_id'], $offer['outcome'], $offer['moved']], $answer['offers']));
        // Each within its own product.
        $this->assertSame([$laptop->product_id, $drive->product_id], [$laptopUnit->fresh()->variant->product_id, $driveUnit->fresh()->variant->product_id]);
        $this->assertSame([2, 1, 1], [$laptop->fresh()->quantity, $drive->fresh()->quantity, $already->fresh()->quantity]);
        $this->assertSame([[$laptopUnit->fresh()->product_variant_id, 'used', '450.00', 1], [$laptop->id, 'new', '1000.00', 2]], $this->storefront($laptop->product));
        // One message, one operation in the audit.
        $this->assertSame(1, AiOperation::query()->where('tool', 'OfferUnits')->count());

        // Nothing named asks for anything new: refused, as the window refuses it.
        $answer = $this->offerUnits(['items' => [['ref' => $alreadyUnit->code]], 'condition' => 'used', 'price' => 450]);
        $this->assertSame([false, 'refused'], [$answer['ok'], $answer['problems'][0]['reason']]);
        $this->assertStringContainsString('менять нечего', $answer['problems'][0]['hint']);
    }

    public function test_a_wrong_ref_among_right_ones_writes_nothing_and_says_what_it_found(): void
    {
        $laptop = $this->variant(quantity: 2, price: 1000, extra: ['sku' => 'T14-G4']);
        [$first, $second] = $laptop->stockUnits()->orderBy('id')->get()->all();
        app(StockUnits::class)->sell($second, '1000');
        $nothingWritten = fn () => $this->assertSame([1, 1, [$first->id]],
            [ProductVariant::query()->count(), $laptop->fresh()->quantity, $laptop->stockUnits()->inStock()->pluck('id')->all()]);

        foreach ([
            [[['ref' => $first->code], ['ref' => 'нет такого']], 'not_found'],
            [[['ref' => $first->code], ['ref' => $second->code]], 'not_in_stock'],
            [[['ref' => 'T14-G4', 'quantity' => 2]], 'not_in_stock'],
            // Two refs of one configuration ask for more than it has: counted together.
            [[['ref' => $first->code], ['ref' => 'variant:'.$laptop->id]], 'not_in_stock'],
        ] as [$items, $reason]) {
            $answer = $this->offerUnits(['items' => $items, 'condition' => 'used', 'price' => 700]);
            $this->assertSame([false, false, $reason], [$answer['ok'], $answer['changed'], $answer['problems'][0]['reason']]);
            $nothingWritten();
        }
        // A candidate says its condition and price, so offers of one product are told apart.
        $answer = $this->offerUnits(['items' => [['ref' => $second->code]], 'price' => 700]);
        $this->assertSame(['unit:'.$second->code, StockUnit::SOLD, 'new', 1000], array_values(array_intersect_key($answer['problems'][0]['candidates'][0],
            ['ref' => true, 'status' => true, 'condition' => true, 'price' => true])));
        // Nothing to sell them as, or a group the shop does not have: asked, not guessed.
        $this->assertSame('nothing_asked', $this->offerUnits(['items' => [['ref' => $first->code]]])['problems'][0]['reason']);
        CustomerGroup::query()->create(['name' => 'Wholesale']);
        $answer = $this->offerUnits(['items' => [['ref' => $first->code]], 'price' => 700, 'group_prices' => [['group' => 'Partners', 'price' => 650]]]);
        $this->assertSame(['group_not_found', ['Wholesale']], [$answer['problems'][0]['reason'], $answer['problems'][0]['candidates']]);
        $nothingWritten();
        $this->assertSame(0, AiOperation::query()->where('tool', 'OfferUnits')->count());
    }

    public function test_a_refusal_in_the_middle_of_a_message_takes_back_what_was_moved_before_it(): void
    {
        $laptop = $this->variant(quantity: 2, price: 1000, extra: ['sku' => 'T14-G4']);
        $drive = $this->variant($this->product('Samsung PM9A1 512 GB'), quantity: 2, price: 1500, extra: ['sku' => 'PM9A1-512']);
        // Another product holds the drive's code in the condition asked: the drive's items cannot be offered so.
        $this->variant($this->product('Samsung PM9A1 512 GB used'), quantity: 0, price: 900, condition: 'used', extra: ['sku' => 'PM9A1-512']);

        $answer = $this->offerUnits(['items' => [['ref' => 'variant:'.$laptop->id], ['ref' => 'variant:'.$drive->id]], 'condition' => 'used', 'price' => 800]);

        $this->assertSame([false, 'refused'], [$answer['ok'], $answer['problems'][0]['reason']]);
        $this->assertStringContainsString('уже у товара #', $answer['problems'][0]['hint']);
        // The laptop's item had moved before the drive was refused: it is back, and no offer was made.
        $this->assertSame([1, 1, 2, 2], [$laptop->product->variants()->count(), $drive->product->variants()->count(), $laptop->fresh()->quantity, $drive->fresh()->quantity]);
        $this->assertDatabaseHas('ai_operations', ['tool' => 'OfferUnits', 'status' => 'failed']);
    }

    public function test_a_product_of_two_offers_named_by_its_id_is_asked_about_with_both_offers_named(): void
    {
        $new = $this->variant(quantity: 2, price: 1000);
        $used = $this->variant($new->product, quantity: 1, price: 700, condition: 'used');

        $answer = $this->offerUnits(['items' => [['ref' => (string) $new->product_id]], 'price' => 650]);

        $this->assertSame([false, 'ambiguous'], [$answer['ok'], $answer['problems'][0]['reason']]);
        $this->assertSame([['variant:'.$new->id, 'new', 1000, 2], ['variant:'.$used->id, 'used', 700, 1]],
            array_map(fn (array $candidate): array => [$candidate['ref'], $candidate['condition'], $candidate['price'], $candidate['in_stock']], $answer['problems'][0]['candidates']));
        $this->assertSame(['1000.00', '700.00'], [$new->fresh()->price, $used->fresh()->price]);
        // The catalog search says the product has two offers, so the bot can ask before anything is written.
        $found = json_decode((string) (new SearchCatalog($this->ask('Lenovo T14')))->handle(new Request(['query' => 'Lenovo ThinkPad T14'])), true);
        $this->assertSame([['variant:'.$new->id, 'new', 1000, 2], ['variant:'.$used->id, 'used', 700, 1]],
            array_map(fn (array $offer): array => [$offer['ref'], $offer['condition'], $offer['price'], $offer['in_stock']], $found['products'][0]['offers']));
    }

    public function test_the_catalog_search_names_a_configuration_without_a_price_with_none_and_what_the_site_shows_offers_only_priced_ones(): void
    {
        $new = $this->variant(quantity: 2, price: 1000, extra: ['sku' => 'T14-G4']);
        $waiting = $this->variant($new->product, quantity: 1, price: 0, condition: 'refurbished');
        $used = $this->variant($new->product, quantity: 1, price: 700, condition: 'used');
        $offers = fn (array $input): array => array_map(fn (array $offer): array => [$offer['ref'], $offer['price']],
            json_decode((string) (new SearchCatalog($this->ask('Lenovo T14')))->handle(new Request($input)), true)['products'][0]['offers']);

        // Switched on and waiting for a price, it is the one a price is given to: named, with none (0 is no price).
        $this->assertSame([['variant:'.$new->id, 1000], ['variant:'.$waiting->id, null], ['variant:'.$used->id, 700]],
            $offers(['query' => 'Lenovo ThinkPad T14']));
        // What the site shows (decision of 2026-12-19): only the configurations with a price, whichever way the product was found.
        foreach (['Lenovo ThinkPad T14', 'T14-G4'] as $query) {
            $this->assertSame([['variant:'.$new->id, 1000], ['variant:'.$used->id, 700]], $offers(['query' => $query, 'active_only' => true]), $query);
        }
    }

    public function test_prices_for_groups_are_given_by_the_groups_name(): void
    {
        $wholesale = CustomerGroup::query()->create(['name' => 'Wholesale']);
        $partners = CustomerGroup::query()->create(['name' => 'Partners']);
        $source = $this->variant(quantity: 3, price: 1000, extra: ['group_prices' => [$wholesale->id => 950, $partners->id => 900]]);

        $answer = $this->offerUnits(['items' => [['ref' => 'variant:'.$source->id]], 'condition' => 'used', 'price' => 800,
            'group_prices' => [['group' => ' wholesale ', 'price' => 750]]]);

        $copy = $source->product->variants()->where('condition', 'used')->sole();
        // Only the price named: a group not named pays what everybody pays for these items, never the dearer offer's.
        $this->assertSame([$wholesale->id => '750.00'], $copy->groupPrices()->pluck('price', 'customer_group_id')->all());
        $this->assertSame([['group' => 'Wholesale', 'price' => 750]], $answer['offers'][0]['offer']['group_prices']);
        $this->assertSame([$wholesale->id => '950.00', $partners->id => '900.00'], $source->groupPrices()->orderBy('customer_group_id')->pluck('price', 'customer_group_id')->all());

        // The whole configuration priced anew: the group named gets its price, the one not named loses the old one and is named.
        $alone = $this->variant($this->product('Samsung PM9A1 512 GB'), quantity: 1, price: 1000, extra: ['group_prices' => [$wholesale->id => 950, $partners->id => 900]]);
        $answer = $this->offerUnits(['items' => [['ref' => 'variant:'.$alone->id]], 'price' => 800, 'group_prices' => [['group' => 'Wholesale', 'price' => 750]]]);
        $this->assertSame(['configuration_changed', [['group' => 'Wholesale', 'price' => 750]], ['Partners']],
            [$answer['offers'][0]['outcome'], $answer['offers'][0]['offer']['group_prices'], $answer['offers'][0]['group_prices_dropped']]);
        $this->assertSame([$wholesale->id => '750.00'], $alone->groupPrices()->pluck('price', 'customer_group_id')->all());
    }

    public function test_items_offered_without_a_price_are_said_to_have_none_and_the_site_shows_what_still_has_one(): void
    {
        $wholesale = CustomerGroup::query()->create(['name' => 'Wholesale']);
        $source = $this->variant(quantity: 2, price: 1000);
        [$first, $second] = $source->stockUnits()->orderBy('id')->get()->all();

        // A price of 0 is no price (decision of 2026-12-19): the offer made has none, and the site offers only the one that has.
        $answer = $this->offerUnits(['items' => [['ref' => $first->code]], 'condition' => 'used', 'price' => 0]);
        $copy = $source->product->variants()->where('condition', 'used')->sole();
        $this->assertSame(['own_offer', ['ref' => 'variant:'.$copy->id, 'condition' => 'used', 'price' => null, 'currency' => 'CZK', 'in_stock' => 1], true, true, null],
            [$answer['offers'][0]['outcome'], $answer['offers'][0]['offer'], $answer['offers'][0]['on_sale'], $answer['offers'][0]['shown_on_site'],
                $answer['offers'][0]['not_shown_reason']]);
        $this->assertSame([[$source->id, 'new', '1000.00', 1]], $this->storefront($source->product));

        // The last item with a price follows it, and a group's 0 is none either: the configuration itself has no price now,
        // the site no longer shows the product, and the group whose own price went is named.
        $source->update(['group_prices' => [$wholesale->id => 950]]);
        $answer = $this->offerUnits(['items' => [['ref' => $second->code]], 'price' => 0, 'group_prices' => [['group' => 'Wholesale', 'price' => 0]]]);
        $this->assertSame(['configuration_changed', null, ['Wholesale'], true, false, Product::NO_PRICE],
            [$answer['offers'][0]['outcome'], $answer['offers'][0]['offer']['price'], $answer['offers'][0]['group_prices_dropped'],
                $answer['offers'][0]['on_sale'], $answer['offers'][0]['shown_on_site'], $answer['offers'][0]['not_shown_reason']]);
        $this->assertArrayNotHasKey('group_prices', $answer['offers'][0]['offer']);
        $this->assertSame([0, []], [$source->groupPrices()->count(), $this->storefront($source->product)]);
    }

    public function test_items_that_came_appear_with_their_purchase_and_serial_numbers_once_per_message(): void
    {
        $this->travelTo('2026-12-19 12:00:00');
        Supplier::named('Пётр');
        $variant = $this->variant(quantity: 1, price: 1200, extra: ['sku' => 'T14-G4']);
        $update = $this->ask('пришло 3 штуки по 900 от Петра, накладная 114');
        $input = ['ref' => 'T14-G4', 'quantity' => 3, 'purchase_price' => 900, 'supplier' => 'пётр', 'purchase_document' => '114',
            'purchased_at' => '2026-12-18', 'serial_numbers' => ['SN-1', ' SN-2 ']];

        $answer = $this->tool(ReceiveStock::class, $input, $update);

        $units = $variant->stockUnits()->orderByDesc('id')->take(3)->get()->reverse()->values();
        $this->assertSame([true, 3, 'received', 0], [$answer['ok'], $answer['received'], $answer['outcome'], $answer['without_purchase_price']]);
        $this->assertSame([['unit' => $units[0]->code, 'serial_number' => 'SN-1'], ['unit' => $units[1]->code, 'serial_number' => 'SN-2'],
            ['unit' => $units[2]->code, 'serial_number' => null]], $answer['units']);
        $this->assertSame([900, 'CZK', '2026-12-18', 'Пётр', '114'], [$answer['purchase_price'], $answer['currency'], $answer['purchased_at'],
            $answer['supplier'], $answer['purchase_document']]);
        $this->assertSame([['900.00', '2026-12-18', 'Пётр', '114']], $units->map(fn (StockUnit $unit): array => [$unit->purchase_price,
            $unit->purchased_at->toDateString(), $unit->supplier, $unit->purchase_document])->unique()->values()->all());
        // In stock, on the site and in the books.
        $this->assertSame([4, ProductVariant::IN_STOCK], [$variant->fresh()->quantity, $variant->fresh()->stock_status]);
        $this->assertSame(['product_id' => $variant->product_id, 'title' => 'Lenovo ThinkPad T14', 'in_stock' => 4, 'on_sale' => true,
            'shown_on_site' => true, 'not_shown_reason' => null], $answer['product']);
        $this->assertSame([['ref' => 'variant:'.$variant->id, 'condition' => 'new', 'price' => 1200, 'currency' => 'CZK', 'in_stock' => 4]], $answer['offers']);
        $books = app(StockBooks::class)->summary();
        $this->assertSame([4, 1, 3, 2700.0], [$books['in_stock'], $books['unpriced'], $books['bought_count'], $books['bought']]);
        $this->assertOperation($answer, 'ReceiveStock', 'receive_stock');

        // The same message handled again receives nothing again: the operation written once answers.
        $again = $this->tool(ReceiveStock::class, $input, $update);
        $this->assertSame([$answer['operation_id'], 4, 1], [$again['operation_id'], $variant->fresh()->quantity,
            AiOperation::query()->where('tool', 'ReceiveStock')->count()]);
        // Another message is another purchase.
        $this->tool(ReceiveStock::class, ['ref' => 'T14-G4', 'quantity' => 1, 'purchase_price' => 900]);
        $this->assertSame(5, $variant->fresh()->quantity);
    }

    public function test_the_same_message_receives_nothing_again_after_its_items_got_an_offer_of_their_own(): void
    {
        $laptop = $this->variant(quantity: 2, price: 1200);
        $drive = $this->variant($this->product('Samsung PM9A1 512 GB'), quantity: 1, price: 1500, extra: ['sku' => 'PM9A1-512']);

        // The first call makes the offer the items are sold as; the same words then find that offer instead of the
        // configuration they named before. The operation is the message and what it asked, so it answers again.
        foreach ([[$laptop, 'product:'.$laptop->product_id], [$drive, 'PM9A1-512']] as [$variant, $ref]) {
            $update = $this->ask('пришли три б/у по 500, продавать за 900');
            $input = ['ref' => $ref, 'quantity' => 3, 'purchase_price' => 500, 'condition' => 'used', 'price' => 900];
            $first = $this->tool(ReceiveStock::class, $input, $update);
            $again = $this->tool(ReceiveStock::class, $input, $update);

            $this->assertSame(['own_offer', $first['operation_id'], $first['units']], [$first['outcome'], $again['operation_id'], $again['units']], $ref);
            $this->assertSame([(int) $variant->quantity + 3, 3], [(int) $variant->product->variants()->sum('quantity'),
                $variant->product->variants()->where('condition', 'used')->sole()->quantity], $ref);
        }
        $this->assertSame(2, AiOperation::query()->where('tool', 'ReceiveStock')->count());
    }

    public function test_items_without_a_purchase_price_are_received_and_said_so(): void
    {
        $this->travelTo('2026-12-19 12:00:00');
        $variant = $this->variant(quantity: 0, price: 1200);

        // A product of one configuration, named by its id, sold out: the items come to it, today.
        $answer = $this->tool(ReceiveStock::class, ['ref' => 'product:'.$variant->product_id, 'quantity' => 2]);

        $this->assertSame([true, 2, 2, null, '2026-12-19'], [$answer['ok'], $answer['received'], $answer['without_purchase_price'],
            $answer['purchase_price'], $answer['purchased_at']]);
        $this->assertSame([2, ProductVariant::IN_STOCK], [$variant->fresh()->quantity, $variant->fresh()->stock_status]);
        $this->assertSame([[$variant->id, 'new', '1200.00', 2]], $this->storefront($variant->product));
        $this->assertSame(2, app(StockBooks::class)->summary()['unpriced']);
    }

    public function test_items_that_came_to_a_sleeping_product_leave_it_asleep_and_say_so(): void
    {
        $variant = $this->variant($this->product('Lenovo ThinkPad T14', onSale: false), quantity: 0, price: 1200);

        $answer = $this->tool(ReceiveStock::class, ['ref' => 'variant:'.$variant->id, 'quantity' => 1, 'purchase_price' => 800]);

        $this->assertSame([true, false, false, Product::OFF_SALE, 1], [$answer['ok'], $answer['product']['on_sale'], $answer['product']['shown_on_site'],
            $answer['product']['not_shown_reason'], $answer['product']['in_stock']]);
        $this->assertStringContainsString('offer to put it back on sale', $answer['hint']);
        $this->assertFalse($variant->product->fresh()->is_active);
        $this->assertSame(1, $variant->fresh()->quantity);

        // A card not published is not on sale either, for its own reason: the hint names that one.
        $card = $this->variant($this->product('Samsung PM9A1 512 GB'), quantity: 0, price: 1500);
        $card->product->update(['status' => 'draft']);
        $answer = $this->tool(ReceiveStock::class, ['ref' => 'variant:'.$card->id, 'quantity' => 1, 'purchase_price' => 900]);
        $this->assertSame([true, false, Product::NOT_PUBLISHED, 1], [$answer['ok'], $answer['product']['on_sale'], $answer['product']['not_shown_reason'],
            $card->fresh()->quantity]);
        $this->assertStringContainsString('card is not published', $answer['hint']);
        $this->assertStringNotContainsString('taken off sale', $answer['hint']);
    }

    public function test_items_that_came_to_a_product_without_a_price_are_in_stock_and_not_on_the_site_until_they_have_one(): void
    {
        // A card confirmed before its price was known (decision of 2026-12-19): on sale, and not on the site.
        $variant = $this->variant(quantity: 0, price: null);

        $answer = $this->tool(ReceiveStock::class, ['ref' => 'variant:'.$variant->id, 'quantity' => 2, 'purchase_price' => 500]);

        // Received, and said as it is: buyers see nothing of a product without a price.
        $this->assertSame([true, 'received', null, [], 2], [$answer['ok'], $answer['outcome'], $answer['offer']['price'], $answer['offers'], $variant->fresh()->quantity]);
        $this->assertSame(['in_stock' => 2, 'on_sale' => true, 'shown_on_site' => false, 'not_shown_reason' => Product::NO_PRICE],
            array_intersect_key($answer['product'], ['in_stock' => true, 'on_sale' => true, 'shown_on_site' => true, 'not_shown_reason' => true]));
        $this->assertArrayNotHasKey('hint', $answer);
        $this->assertSame([], $this->storefront($variant->product));

        // Items that came with the price they sell at: an offer of their own at that price, and the site shows the product by it.
        $answer = $this->tool(ReceiveStock::class, ['ref' => 'variant:'.$variant->id, 'quantity' => 1, 'purchase_price' => 500, 'price' => 900]);
        $priced = $variant->product->variants()->whereKeyNot($variant->id)->sole();
        $this->assertSame(['own_offer', [['ref' => 'variant:'.$priced->id, 'condition' => 'new', 'price' => 900, 'currency' => 'CZK', 'in_stock' => 1]], true, null],
            [$answer['outcome'], $answer['offers'], $answer['product']['shown_on_site'], $answer['product']['not_shown_reason']]);
        $this->assertSame([[$priced->id, 'new', '900.00', 1]], $this->storefront($variant->product));
    }

    public function test_items_that_came_to_be_sold_otherwise_get_their_offer_in_the_same_step(): void
    {
        $variant = $this->variant(quantity: 2, price: 1200, extra: ['sku' => 'T14-G4']);
        [$first, $second] = $variant->stockUnits()->orderBy('id')->get()->all();

        // Three used ones to be sold at 900: an offer of their own; what was in stock stays as it was.
        $answer = $this->tool(ReceiveStock::class, ['ref' => 'T14-G4', 'quantity' => 3, 'purchase_price' => 500, 'condition' => 'used', 'price' => 900]);

        $used = $variant->product->variants()->where('condition', 'used')->sole();
        $this->assertSame(['own_offer', ['ref' => 'variant:'.$used->id, 'condition' => 'used', 'price' => 900, 'currency' => 'CZK', 'in_stock' => 3]],
            [$answer['outcome'], $answer['offer']]);
        $this->assertSame([[$first->id, $second->id], 3, 5], [$variant->stockUnits()->orderBy('id')->pluck('id')->all(), $used->quantity, $answer['product']['in_stock']]);
        $this->assertSame([[$used->id, 'used', '900.00', 3], [$variant->id, 'new', '1200.00', 2]], $this->storefront($variant->product));
        $this->assertSame(array_column($answer['units'], 'unit'), $used->stockUnits()->orderBy('id')->pluck('code')->all());

        // The product of two offers named by its id: the offer that sells them so takes them.
        $answer = $this->tool(ReceiveStock::class, ['ref' => (string) $variant->product_id, 'quantity' => 1, 'purchase_price' => 450, 'condition' => 'used', 'price' => 900]);
        $this->assertSame(['received', 4], [$answer['outcome'], $used->fresh()->quantity]);
        // Said otherwise, it is asked which, with both offers named.
        $answer = $this->tool(ReceiveStock::class, ['ref' => 'product:'.$variant->product_id, 'quantity' => 1]);
        $this->assertSame([false, 'ambiguous', [['new', 1200], ['used', 900]]], [$answer['ok'], $answer['problems'][0]['reason'],
            array_map(fn (array $candidate): array => [$candidate['condition'], $candidate['price']], $answer['problems'][0]['candidates'])]);
        // A price buyers are to pay that an offer of the product has: the items join it.
        $answer = $this->tool(ReceiveStock::class, ['ref' => 'variant:'.$variant->id, 'quantity' => 1, 'condition' => 'used', 'price' => 900]);
        $this->assertSame(['joined_offer', 5, 2], [$answer['outcome'], $used->fresh()->quantity, $variant->fresh()->quantity]);

        // A configuration switched off offers nothing: the product named by its id is asked about, its items are not hidden there.
        $used->update(['is_active' => false]);
        $answer = $this->tool(ReceiveStock::class, ['ref' => 'product:'.$variant->product_id, 'quantity' => 1, 'condition' => 'used', 'price' => 900]);
        $this->assertSame([false, 'ambiguous', 5], [$answer['ok'], $answer['problems'][0]['reason'], $used->fresh()->quantity]);
    }

    public function test_items_that_came_to_a_sold_out_configuration_to_be_sold_otherwise_change_it_as_the_window_would(): void
    {
        $group = CustomerGroup::query()->create(['name' => 'Wholesale']);
        $variant = $this->variant(quantity: 1, price: 1200, extra: ['group_prices' => [$group->id => 1100]]);
        app(StockUnits::class)->sell($variant->stockUnits()->sole(), '1200');

        // Every item it has is one that came: the configuration itself is sold so now, its sale stays in the books, and the
        // group's price of the dearer offer does not stay over the cheaper one - the answer names the group, so it is said.
        $answer = $this->tool(ReceiveStock::class, ['ref' => 'variant:'.$variant->id, 'quantity' => 2, 'purchase_price' => 500,
            'serial_numbers' => ['SN-7'], 'condition' => 'used', 'price' => 900]);

        $this->assertSame(['configuration_changed', ['ref' => 'variant:'.$variant->id, 'condition' => 'used', 'price' => 900, 'currency' => 'CZK', 'in_stock' => 2], ['Wholesale']],
            [$answer['outcome'], $answer['offer'], $answer['group_prices_dropped']]);
        $this->assertSame([1, 2, ProductVariant::IN_STOCK, 0], [$variant->product->variants()->count(), $variant->fresh()->quantity,
            $variant->fresh()->stock_status, $variant->groupPrices()->count()]);
        $this->assertSame(['SN-7', null], array_column($answer['units'], 'serial_number'));
        $this->assertSame([[$variant->id, 'used', '900.00', 2]], $this->storefront($variant->product));
        $this->assertSame(['1200.00', 1], [$variant->stockUnits()->where('status', StockUnit::SOLD)->sole()->sold_price, app(StockBooks::class)->summary()['sold_count']]);
    }

    public function test_an_arrival_that_cannot_be_told_writes_nothing(): void
    {
        $this->travelTo('2026-12-19 12:00:00');
        $variant = $this->variant(quantity: 1, price: 1200);

        foreach ([
            [['ref' => 'нет такого', 'quantity' => 1], 'not_found'],
            [['ref' => 'variant:'.$variant->id, 'quantity' => 1, 'serial_numbers' => ['A', 'B']], 'too_many_serial_numbers'],
            [['ref' => 'variant:'.$variant->id, 'quantity' => 2, 'serial_numbers' => ['A', 'a']], 'serial_number_twice'],
            [['ref' => 'variant:'.$variant->id, 'quantity' => 1, 'purchased_at' => '2027-01-05'], 'wrong_day'],
            [['ref' => 'variant:'.$variant->id, 'quantity' => 1, 'purchased_at' => 'когда-то'], 'wrong_day'],
        ] as [$input, $reason]) {
            $answer = $this->tool(ReceiveStock::class, $input);
            $this->assertSame([false, 0, $reason], [$answer['ok'], $answer['received'], $answer['problems'][0]['reason']]);
        }
        $this->assertSame([1, 1], [$variant->fresh()->quantity, StockUnit::query()->count()]);
    }

    public function test_the_whole_configuration_is_refused_a_code_of_another_product_in_words_and_names_the_offers_it_did_not_change(): void
    {
        $holder = $this->variant($this->product('Holder'), quantity: 0, extra: ['gtin' => '4006381333931']);
        $usedHolder = $this->variant($this->product('Used holder'), quantity: 0, condition: 'used', extra: ['sku' => 'T14-G4']);
        $mine = $this->variant(quantity: 2, price: 1000, extra: ['sku' => 'T14-G4', 'gtin' => '5901234123457']);
        $used = $this->variant($mine->product, quantity: 1, price: 700, condition: 'used', extra: ['sku' => 'OWN-USED']);

        // The code held by another product: said in words, with that product named, and nothing written.
        $answer = $this->tool(UpdateVariant::class, ['variant_id' => $mine->id, 'gtin' => '4006381333931']);
        $this->assertSame([false, $holder->product_id, 'Holder', 'gtin'], [$answer['ok'], $answer['held_by']['product_id'], $answer['held_by']['title'], $answer['held_by']['field']]);
        $this->assertStringContainsString('уже у товара #'.$holder->product_id.' «Holder»', $answer['refused']);
        // A condition that brings the configuration's code into another product's place, the same.
        $answer = $this->tool(UpdateVariant::class, ['variant_id' => $mine->id, 'condition' => 'used']);
        $this->assertSame([false, $usedHolder->product_id, 'sku'], [$answer['ok'], $answer['held_by']['product_id'], $answer['held_by']['field']]);
        $this->assertSame(['5901234123457', 'new'], [$mine->fresh()->gtin, $mine->fresh()->condition]);
        $this->assertSame(2, AiOperation::query()->where('tool', 'UpdateVariant')->where('status', 'failed')->count());

        // A price for the whole configuration of a product with another offer: that offer is named as not changed, beside
        // whether the site shows the product after the change.
        $answer = $this->tool(UpdateVariant::class, ['variant_id' => $mine->id, 'price' => 1100]);
        $this->assertSame([true, ['ref' => 'variant:'.$used->id, 'condition' => 'used', 'price' => 700, 'currency' => 'CZK', 'in_stock' => 1], true, true, null],
            [$answer['ok'], $answer['other_offers'][0], $answer['on_sale'], $answer['shown_on_site'], $answer['not_shown_reason']]);
        $this->assertSame(['1100.00', '700.00'], [$mine->fresh()->price, $used->fresh()->price]);
        // A change that is not the offer's says nothing about the others.
        $this->assertArrayNotHasKey('other_offers', $this->tool(UpdateVariant::class, ['variant_id' => $mine->id, 'warranty_months' => 12]));
        // A quantity is not written by hand: a raised one made items nothing was known of, a lowered one a sale nobody made.
        $answer = $this->tool(UpdateVariant::class, ['variant_id' => $mine->id, 'quantity' => 5]);
        $this->assertSame([false, 2], [$answer['ok'], $mine->fresh()->quantity]);
        $this->assertStringContainsString('ReceiveStock', $answer['error']);
    }

    public function test_a_price_taken_from_the_whole_configuration_says_the_site_no_longer_shows_the_product_and_names_the_offer_without_one(): void
    {
        $mine = $this->variant(quantity: 2, price: 1000);
        $used = $this->variant($mine->product, quantity: 1, price: null, condition: 'used');

        // 0 is no price (decision of 2026-12-19): the only price went, the site no longer shows the product, and the other
        // configuration, switched on and waiting for a price, is named with none.
        $answer = $this->tool(UpdateVariant::class, ['variant_id' => $mine->id, 'price' => 0]);
        $this->assertSame([true, true, false, Product::NO_PRICE, null, [['ref' => 'variant:'.$used->id, 'condition' => 'used', 'price' => null, 'currency' => 'CZK', 'in_stock' => 1]]],
            [$answer['ok'], $answer['on_sale'], $answer['shown_on_site'], $answer['not_shown_reason'], $answer['offer']['price'], $answer['other_offers']]);

        // A price for the used one brings the product back to the site; the other is named as it is, without one.
        $answer = $this->tool(UpdateVariant::class, ['variant_id' => $used->id, 'price' => 700]);
        $this->assertSame([true, null, 700, [['ref' => 'variant:'.$mine->id, 'condition' => 'new', 'price' => null, 'currency' => 'CZK', 'in_stock' => 2]]],
            [$answer['shown_on_site'], $answer['not_shown_reason'], $answer['offer']['price'], $answer['other_offers']]);
        $this->assertSame([[$used->id, 'used', '700.00', 1]], $this->storefront($mine->product));
    }

    public function test_the_assistant_has_both_tools_and_the_words_for_them(): void
    {
        $agent = new ServerAssistantAgent($this->ask('…'));
        $tools = collect($agent->tools())->map(fn (object $tool): string => $tool::class)->all();
        $this->assertContains(ReceiveStock::class, $tools);
        $this->assertContains(OfferUnits::class, $tools);
        $instructions = preg_replace('/\s+/', ' ', (string) $agent->instructions());
        $this->assertStringContainsString('Items that came are ReceiveStock, one call', $instructions);
        $this->assertStringContainsString('are OfferUnits', $instructions);
        // A sum that may be the purchase or the price is asked about: a guess would write it into the wrong books.
        $this->assertStringContainsString('A sum that may be either («ещё один за 4500») is not guessed', $instructions);
        $this->assertStringContainsString('закупка это или цена продажи, если не ясно, — спроси', $instructions);
        // What the chat did before - a quantity raised, then the new rows found and described - is gone from the words.
        $this->assertStringNotContainsString('raising or lowering the quantity adds or removes units', $instructions);
        $this->assertStringNotContainsString('запиши их через UpdateVariant', $instructions);
        // A unit is no row the database tool makes: its refusal names the tool that records items that came.
        $database = app(DatabaseOperatorService::class);
        $this->assertThrows(fn () => $database->prepare([['action' => 'create', 'table' => 'stock_units', 'values' => ['serial_number' => 'SN-1']]]),
            ValidationException::class, 'ReceiveStock');
    }

    /** @param  array<string, mixed>  $answer */
    private function assertOperation(array $answer, string $tool, string $action): void
    {
        $operation = AiOperation::query()->findOrFail($answer['operation_id']);
        $this->assertSame([$tool, $action, 'completed'], [$operation->tool, $operation->action, $operation->status]);
        $this->assertSame(array_diff_key($answer, ['operation_id' => true, 'ok' => true]), $operation->result);
    }

    /** @return array<string, mixed> */
    private function offerUnits(array $input): array
    {
        return $this->tool(OfferUnits::class, $input);
    }

    /**
     * @param  class-string  $tool
     * @return array<string, mixed>
     */
    private function tool(string $tool, array $input, ?TelegramUpdate $update = null): array
    {
        return json_decode((string) (new $tool($update ?? $this->ask('…')))->handle(new Request($input)), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<array{0: int, 1: string, 2: ?string, 3: int}> what the storefront offers of the product, as it orders them */
    private function storefront(Product $product): array
    {
        return $product->variants()->offered()->cheapestFirst()->get()
            ->map(fn (ProductVariant $variant): array => [$variant->id, $variant->condition, $variant->price, (int) $variant->quantity])->all();
    }

    private function product(string $title = 'Lenovo ThinkPad T14', bool $onSale = true): Product
    {
        return Product::query()->create(['title' => $title, 'category_id' => Category::query()->where('slug', 'laptops')->value('id'),
            'product_type' => 'laptop', 'status' => 'published', 'is_active' => $onSale, 'published_at' => now()]);
    }

    /** @param  array<string, mixed>  $extra */
    private function variant(?Product $product = null, int $quantity = 3, int|string|null $price = 1000, string $condition = 'new', array $extra = []): ProductVariant
    {
        $product ??= $this->product();

        return $product->variants()->create(['condition' => $condition, 'price' => $price, 'currency' => 'CZK', 'quantity' => $quantity,
            'stock_status' => $quantity > 0 ? ProductVariant::IN_STOCK : ProductVariant::OUT_OF_STOCK,
            'is_default' => ! $product->variants()->exists(), 'is_active' => true, ...$extra]);
    }

    private function ask(string $text): TelegramUpdate
    {
        return TelegramUpdate::create(['update_id' => 970000 + (++$this->updates), 'chat_id' => '98765', 'telegram_user_id' => '12345',
            'text' => $text, 'payload' => [], 'status' => 'processing']);
    }
}
