<?php

namespace Tests\Feature;

use App\Models\AttributeDefinition;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerGroupPrice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\BuyerNotes;
use App\Services\Catalog\CategoryStandard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The start page answers a buyer's questions with what the catalog holds (decision of 2026-12-28): which part fits, what a
 * used one costs beside a new one, what conditions there are and what a sum of money buys. Every count is that of the list
 * its link opens, and what has no fact behind it is not there.
 */
class StorefrontHomeAnswersTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_a_door_counts_what_its_link_lists(): void
    {
        $this->memory();
        foreach ([900, 700, 800] as $price) {
            $this->product('ram', $price, ['module_type' => 'SO-DIMM', 'memory_type' => 'DDR4']);
        }
        // Another spelling of the same place is behind the same door.
        $this->product('ram', 500, ['module_type' => '260-pin SODIMM', 'memory_type' => 'DDR4']);
        foreach ([1, 2, 3] as $number) {
            $this->product('ram', 1000 * $number, ['module_type' => 'UDIMM', 'memory_type' => 'DDR5']);
        }
        // Two are left to the kind's own link, as one with no format written is.
        $this->product('ram', 100, ['module_type' => 'SO-DIMM', 'memory_type' => 'DDR3']);
        $this->product('ram', 100, ['module_type' => 'SO-DIMM', 'memory_type' => 'DDR3']);
        $this->product('ram', 50, ['memory_type' => 'DDR4']);
        // None of these is on the site: sold out, without a price, asleep.
        $this->product('ram', 10, ['module_type' => 'SO-DIMM', 'memory_type' => 'DDR4'], stock: 'out_of_stock');
        $this->product('ram', null, ['module_type' => 'SO-DIMM', 'memory_type' => 'DDR4']);
        $this->product('ram', 20, ['module_type' => 'SO-DIMM', 'memory_type' => 'DDR4'], visible: false);

        $doors = $this->home()['doors'];

        $this->assertNull($doors['server']);
        $this->assertSame([['ram', 'memory', 'ram', 10]], array_map(fn (array $kind): array => [$kind['slug'], $kind['by'], $kind['word'], $kind['count']], $doors['kinds']));
        [$laptop, $desktop] = $doors['kinds'][0]['doors'];
        $this->assertCount(2, $doors['kinds'][0]['doors']);
        $this->assertSame(['laptop', 'DDR4', 4, 500], [$laptop['place'], $laptop['values'][0]['label'], $laptop['count'], (int) $laptop['lowest']['price']]);
        $this->assertSame(['desktop', 'DDR5', 3, 1000], [$desktop['place'], $desktop['values'][0]['label'], $desktop['count'], (int) $desktop['lowest']['price']]);
        foreach ([$laptop, $desktop, $doors['kinds'][0]] as $door) {
            $this->assertSame($door['count'], $this->listed($door['href']));
        }
    }

    public function test_an_unknown_format_is_named_as_the_catalog_writes_it_and_server_memory_stands_apart(): void
    {
        $this->memory();
        foreach ([1, 2, 3] as $number) {
            $this->product('ram', 100 * $number, ['module_type' => 'MiniDIMM', 'memory_type' => 'DDR3']);
        }
        $this->product('ram', 5000, ['module_type' => 'RDIMM', 'memory_type' => 'DDR5']);
        $this->product('ram', 3000, ['module_type' => 'LRDIMM', 'memory_type' => 'DDR4']);

        $doors = $this->home()['doors'];

        // Beside the doors it is said of all the memory for servers at once.
        $this->assertSame([2, 3000], [$doors['server']['count'], (int) $doors['server']['lowest']['price']]);
        $this->assertSame(2, $this->listed($doors['server']['href']));
        [$door] = $doors['kinds'][0]['doors'];
        $this->assertCount(1, $doors['kinds'][0]['doors']);
        $this->assertSame([null, ['MiniDIMM', 'DDR3'], 3], [$door['place'], array_column($door['values'], 'label'), $door['count']]);
        $this->assertSame(3, $this->listed($door['href']));
    }

    public function test_a_kind_has_doors_by_what_its_own_form_asks_and_none_without_it(): void
    {
        $this->form('ssd', ['form_factor', 'drive_bus']);
        $this->form('cpu', ['socket']);
        $this->form('gpu', ['chip']);
        foreach ([1, 2, 3] as $number) {
            $this->product('ssd', 100 * $number, ['form_factor' => 'M.2 2280', 'drive_bus' => 'NVMe']);
            $this->product('cpu', 100 * $number, ['socket' => 'AM5']);
            // A card with a characteristic its kind does not ask for makes no door of it.
            $this->product('gpu', 100 * $number, ['chip' => 'RX', 'form_factor' => 'M.2 2280']);
        }

        $doors = $this->home()['doors'];

        $this->assertEqualsCanonicalizing([['ssd', 'size', 1], ['cpu', 'socket', 1]], array_map(fn (array $kind): array => [$kind['slug'], $kind['by'], count($kind['doors'])], $doors['kinds']));
        foreach ($doors['kinds'] as $kind) {
            $this->assertSame(3, $this->listed($kind['doors'][0]['href']));
        }
    }

    public function test_the_page_takes_the_largest_doors_and_leaves_every_kind_one(): void
    {
        $this->form('ssd', ['form_factor']);
        $this->form('cpu', ['socket']);
        foreach (range(1, 10) as $size) {
            foreach (range(1, 4) as $number) {
                $this->product('ssd', 100, ['form_factor' => "Size {$size}"]);
            }
        }
        foreach (range(1, 3) as $number) {
            $this->product('cpu', 100, ['socket' => 'AM5']);
        }

        $kinds = array_column($this->home()['doors']['kinds'], null, 'slug');

        $this->assertSame([7, 1], [count($kinds['ssd']['doors']), count($kinds['cpu']['doors'])]);
        // The kind's own link has all of it.
        $this->assertSame([40, 40], [$kinds['ssd']['count'], $this->listed($kinds['ssd']['href'])]);
    }

    public function test_one_thing_spelled_in_two_ways_is_one_door_that_ticks_both(): void
    {
        $this->memory();
        $this->form('cpu', ['socket']);
        $this->form('ssd', ['form_factor']);
        foreach (['DDR4', 'DDR4 SDRAM', 'DDR4'] as $index => $type) {
            $this->product('ram', 900 - $index * 100, ['module_type' => 'SO-DIMM', 'memory_type' => $type]);
        }
        foreach (['FCLGA1700', 'LGA 1700', 'LGA1700'] as $socket) {
            $this->product('cpu', 100, ['socket' => $socket]);
        }
        foreach (['M.2 2230', 'M.2 2230, single-sided', 'M.2 2230-S3-M'] as $size) {
            $this->product('ssd', 100, ['form_factor' => $size]);
        }

        $doors = collect($this->home()['doors']['kinds'])->flatMap(fn (array $kind): array => $kind['doors']);

        $this->assertEqualsCanonicalizing([['DDR4', 3], ['1700', 3], ['M.2 2230', 3]], $doors->map(fn (array $door): array => [$door['values'][0]['label'], $door['count']])->all());
        $this->assertSame(700, (int) $doors->first(fn (array $door): bool => $door['place'] === 'laptop')['lowest']['price']);
        foreach ($doors as $door) {
            $this->assertSame(3, $this->listed($door['href']));
        }
    }

    public function test_memory_for_servers_is_never_a_door_however_much_of_it_there_is(): void
    {
        $this->memory();
        foreach ([1, 2, 3, 4] as $number) {
            $this->product('ram', 100 * $number, ['module_type' => 'LRDIMM', 'memory_type' => 'DDR4']);
        }
        // The line about it says RDIMM: with none of these it has nothing to say.
        $this->assertSame(['kinds' => [], 'server' => null], $this->home()['doors']);

        $this->product('ram', 50, ['module_type' => 'Registered DIMM', 'memory_type' => 'DDR4']);
        $doors = $this->home()['doors'];
        $this->assertSame([[], 5], [$doors['kinds'], $doors['server']['count']]);
        $this->assertSame(5, $this->listed($doors['server']['href']));
    }

    public function test_a_door_counts_products_and_only_what_the_catalog_filters_by(): void
    {
        $this->form('cpu', ['socket']);
        foreach ([1, 2, 3] as $number) {
            $product = $this->product('cpu', 100 * $number, ['socket' => 'AM5']);
        }
        $product->variants()->create(['condition' => 'used', 'currency' => 'CZK', 'quantity' => 1, 'stock_status' => 'in_stock', 'is_active' => true, 'price' => 90]);
        $door = $this->home()['doors']['kinds'][0]['doors'][0];
        $this->assertSame([3, 90, 3], [$door['count'], (int) $door['lowest']['price'], $this->listed($door['href'])]);

        AttributeDefinition::query()->where('key', 'socket')->update(['is_filterable' => false]);
        $this->assertSame([], $this->home()['doors']['kinds']);
    }

    public function test_of_equal_doors_the_one_with_the_newest_product_has_the_last_place(): void
    {
        $this->form('ssd', ['form_factor']);
        foreach ([1, 2, 3] as $round) {
            foreach (range(1, 9) as $size) {
                $this->product('ssd', 100, ['form_factor' => "Size {$size}"]);
            }
        }
        $named = fn (): array => collect($this->home()['doors']['kinds'][0]['doors'])->map(fn (array $door): string => $door['values'][0]['label'])->sort()->values()->all();
        $this->assertSame(array_map(fn (int $size): string => "Size {$size}", range(2, 9)), $named());

        // The first of them is sold and another like it comes.
        Product::query()->orderBy('id')->firstOrFail()->update(['is_active' => false]);
        $this->product('ssd', 100, ['form_factor' => 'Size 1']);
        $this->assertSame(array_map(fn (int $size): string => "Size {$size}", [1, ...range(3, 9)]), $named());
    }

    public function test_a_pair_is_a_new_and_a_used_offer_whose_main_characteristics_are_equal(): void
    {
        $this->memory();
        $facts = ['module_type' => 'SO-DIMM', 'memory_type' => 'DDR4', 'module_capacity' => '16 GB'];
        $new = $this->product('ram', 1000, $facts);
        $used = $this->product('ram', 900, $facts, condition: 'used');
        // One is of another type, one is opened, one has no photo.
        $this->product('ram', 300, ['memory_type' => 'DDR5'] + $facts, condition: 'used');
        $this->product('ram', 950, $facts, condition: 'open_box');
        $this->product('ram', 100, $facts, condition: 'used', photo: false);

        $pairs = $this->home()['pairs'];

        $this->assertCount(1, $pairs);
        // The newer offer first, each with its own condition and price.
        $this->assertSame([[$new->id, 'new', 1000], [$used->id, 'used', 900]],
            array_map(fn (array $offer): array => [$offer['id'], $offer['condition'], (int) $offer['price']], $pairs[0]['offers']));
        $this->assertSame(['module_type', 'memory_type', 'module_capacity'], array_column($pairs[0]['same'], 'key'));
        foreach ($pairs[0]['offers'] as $offer) {
            $this->assertNotEmpty($offer['image']);
            $this->get($offer['url'])->assertOk();
        }
    }

    public function test_one_characteristic_that_differs_is_enough_for_no_pair(): void
    {
        $facts = ['module_type' => 'SO-DIMM', 'memory_type' => 'DDR4', 'module_capacity' => '16 GB'];
        foreach (['module_type' => 'LPCAMM2', 'memory_type' => 'DDR5', 'module_capacity' => '32 GB'] as $key => $other) {
            $this->memory();
            $new = $this->product('ram', 1000, $facts);
            $used = $this->product('ram', 800, [$key => $other] + $facts, condition: 'used');
            $this->assertSame([], $this->home()['pairs'], $key);
            // It is that one alone that parted them.
            AttributeValue::query()->where('product_id', $used->id)->whereRelation('definition', 'key', $key)->firstOrFail()->update(['value' => $facts[$key]]);
            $this->assertCount(1, $this->home()['pairs'], $key);
            Product::query()->whereKey([$new->id, $used->id])->update(['is_active' => false]);
        }
    }

    public function test_a_pair_compares_the_main_section_without_codes_and_an_offer_by_its_own_values(): void
    {
        $this->form('ram', ['memory_type', 'module_capacity', 'mpn'], extra: ['lighting']);
        $this->product('ram', 1000, ['memory_type' => 'DDR4', 'module_capacity' => '16 GB', 'mpn' => 'ABC-1', 'lighting' => 'Yes']);
        $used = $this->product('ram', 800, ['memory_type' => 'DDR4', 'module_capacity' => '16 GB', 'mpn' => 'XYZ-2', 'lighting' => 'No'], condition: 'used');
        $this->assertSame([['memory_type', 'module_capacity']], array_map(fn (array $pair): array => array_column($pair['same'], 'key'), $this->home()['pairs']));

        AttributeValue::query()->create(['attribute_definition_id' => $this->definition('module_capacity')->id,
            'product_variant_id' => $used->variants()->value('id'), 'value' => '32 GB']);
        $this->assertSame([], $this->home()['pairs']);
    }

    public function test_a_kit_is_no_pair_for_a_single_module_however_it_is_written(): void
    {
        $this->definition('capacity')->update(['data_type' => 'number', 'default_unit' => 'GB']);
        $this->form('ram', ['memory_type', 'capacity']);
        $this->product('ram', 800, ['memory_type' => 'DDR4', 'capacity' => '32 GB', 'module_count' => '1 module'], condition: 'used');
        foreach ([['capacity' => '32 GB (2 × 16 GB)'], ['capacity' => '32 GB (2 modules)'], ['capacity' => '32 GB (kit of 2)'], ['module_count' => '2'], ['module_count' => '2 modules'],
            ['module_count' => 'Kit of 2'], ['module_count' => 'dva'], ['memory_layout' => '2 × 16 GB'], ['title' => 'Example Memory 32GB (2x16GB) DDR4']] as $written) {
            $kit = $this->product('ram', 1000, Arr::except($written, 'title') + ['memory_type' => 'DDR4', 'capacity' => '32 GB']);
            $kit->update(Arr::only($written, 'title'));
            $this->assertSame([], $this->home()['pairs'], json_encode($written, JSON_UNESCAPED_UNICODE));
            $kit->update(['is_active' => false]);
        }

        $this->product('ram', 1000, ['memory_type' => 'DDR4', 'capacity' => '32 GB']);
        $this->assertCount(1, $this->home()['pairs']);
    }

    public function test_a_laptop_with_two_modules_in_it_is_one_piece(): void
    {
        $this->definition('capacity')->update(['data_type' => 'number', 'default_unit' => 'GB']);
        $this->form('laptop', ['socket', 'capacity']);
        $laptop = $this->product('laptop', 1000, ['socket' => 'BGA', 'capacity' => '32 GB (2 × 16 GB)']);
        $this->product('laptop', 800, ['socket' => 'BGA', 'capacity' => '32 GB'], condition: 'used');
        $this->assertSame([], $this->home()['pairs']);

        Product::query()->update(['product_type' => 'laptop']);
        $this->assertCount(1, $this->home()['pairs']);
    }

    public function test_memory_for_servers_makes_no_pair(): void
    {
        $this->form('ram', ['module_type', 'memory_type', 'buffered']);
        $prices = ['new' => 1000, 'open_box' => 900, 'used' => 800];
        foreach ([['module_type' => 'RDIMM', 'buffered' => 'Yes'], ['module_type' => 'LRDIMM', 'buffered' => 'Yes'], ['module_type' => '1Rx8', 'buffered' => 'Registered']] as $facts) {
            foreach ($prices as $condition => $price) {
                $this->product('ram', $price, $facts + ['memory_type' => 'DDR4'], condition: $condition);
            }
        }
        $this->assertSame([], $this->home()['pairs']);
    }

    public function test_one_thing_spelled_in_two_ways_is_alike_and_named_by_the_shorter(): void
    {
        $this->memory();
        $this->product('ram', 1000, ['module_type' => '260-pin SO-DIMM', 'memory_type' => 'DDR4', 'module_capacity' => '16 GB']);
        $this->product('ram', 800, ['module_type' => 'SODIMM', 'memory_type' => 'DDR4 SDRAM', 'module_capacity' => '16 GB'], condition: 'used');

        $this->assertSame([['SODIMM', 'DDR4', '16 GB']], array_map(fn (array $pair): array => array_column($pair['same'], 'value'), $this->home()['pairs']));
    }

    public function test_prices_in_two_currencies_and_a_sold_out_offer_make_no_pair(): void
    {
        $this->form('ssd', ['form_factor']);
        $this->product('ssd', 1000, ['form_factor' => 'M.2 2280']);
        $used = $this->product('ssd', 800, ['form_factor' => 'M.2 2280'], condition: 'used');
        $this->assertCount(1, $this->home()['pairs']);

        $used->variants()->update(['currency' => 'EUR']);
        $this->assertSame([], $this->home()['pairs']);

        // Shown on purpose with nothing left of it: nobody can buy it.
        $used->variants()->update(['currency' => 'CZK', 'quantity' => 0, 'stock_status' => 'out_of_stock']);
        $used->update(['show_sold_out' => true]);
        $home = $this->home();
        $this->assertSame([2, []], [$home['stats']['products'], $home['pairs']]);
    }

    public function test_an_offer_in_another_currency_cancels_no_pair(): void
    {
        $this->form('ssd', ['form_factor']);
        $facts = ['form_factor' => 'M.2 2280'];
        $new = $this->product('ssd', 1000, $facts);
        $used = $this->product('ssd', 800, $facts, condition: 'used');
        $other = $this->product('ssd', 40, $facts);
        // Forty of the same money is a better offer; forty of another is nothing to compare with.
        $this->assertSame([], $this->paired());
        $other->variants()->update(['currency' => 'EUR']);
        $this->assertSame([[$new->id, $used->id]], $this->paired());
    }

    public function test_what_is_sold_out_and_shown_on_purpose_is_counted_and_names_no_price(): void
    {
        $this->form('cpu', ['socket']);
        foreach ([1000, 2000, 3000, 4000, 5000] as $price) {
            $this->product('cpu', $price, ['socket' => 'AM5']);
        }
        $this->product('cpu', 100, ['socket' => 'AM5'], stock: 'out_of_stock')->update(['show_sold_out' => true]);
        $this->product('cpu', 50, ['socket' => 'AM5'], condition: 'used', stock: 'out_of_stock')->update(['show_sold_out' => true]);

        $home = $this->home();

        [$kind] = $home['doors']['kinds'];
        [$door] = $kind['doors'];
        [$new, $used] = $home['conditions'];
        $this->assertSame([7, 1000, 7], [$door['count'], (int) $door['lowest']['price'], $this->listed($door['href'])]);
        $this->assertSame([6, 1000, 6], [$new['count'], (int) $new['lowest']['price'], $this->listed($new['href'])]);
        // Nothing of it can be bought: it is counted, and no price is said.
        $this->assertSame([1, null, 1], [$used['count'], $used['lowest'], $this->listed($used['href'])]);
        $this->assertSame([1000, 1000], [(int) $home['stats']['lowest']['price'], (int) $home['board']['kinds'][0]['lowest']['price']]);
        foreach ($home['budgets']['ranges'] as $range) {
            $this->assertSame($range['count'], $this->listed($range['href']));
        }
    }

    public function test_two_offers_that_say_too_little_are_no_pair(): void
    {
        $this->form('ram', ['module_type', 'memory_type', 'module_capacity', 'module_speed']);
        // Only the type is written on both: nobody knows whether the rest is alike.
        $new = $this->product('ram', 1000, ['memory_type' => 'DDR4']);
        $used = $this->product('ram', 500, ['memory_type' => 'DDR4'], condition: 'used');
        $this->assertSame([], $this->home()['pairs']);

        foreach ([$new, $used] as $product) {
            $this->state($product, 'module_capacity', '16 GB');
        }
        $this->assertCount(1, $this->home()['pairs']);
    }

    public function test_an_offer_that_does_not_state_what_the_other_states_is_no_pair_for_it(): void
    {
        $this->form('ram', ['module_type', 'memory_type', 'module_speed', 'module_capacity']);
        $facts = ['module_type' => 'SO-DIMM', 'memory_type' => 'DDR4', 'module_speed' => '3200'];
        foreach (['new' => 'used', 'used' => 'new'] as $silent => $speaking) {
            $one = $this->product('ram', $silent === 'new' ? 1000 : 800, $facts, condition: $silent);
            $other = $this->product('ram', $speaking === 'new' ? 1000 : 800, $facts + ['module_capacity' => '32 GB'], condition: $speaking);
            $this->assertSame([], $this->home()['pairs'], "{$silent} says nothing of its capacity");
            $this->state($one, 'module_capacity', '32 GB');
            $this->assertCount(1, $this->home()['pairs'], $silent);
            Product::query()->whereKey([$one->id, $other->id])->update(['is_active' => false]);
        }
    }

    public function test_what_the_form_does_not_require_may_be_stated_by_one_of_the_two_and_is_not_named_then(): void
    {
        $this->form('ram', ['memory_type', 'module_capacity', 'cas_latency'], required: ['memory_type', 'module_capacity']);
        $facts = ['memory_type' => 'DDR4', 'module_capacity' => '32 GB'];
        foreach (['new' => 'used', 'used' => 'new'] as $silent => $speaking) {
            $one = $this->product('ram', $silent === 'new' ? 1000 : 800, $facts, condition: $silent);
            $other = $this->product('ram', $speaking === 'new' ? 1000 : 800, $facts + ['cas_latency' => 'CL22'], condition: $speaking);
            $this->assertSame([['memory_type', 'module_capacity']], $this->named(), "{$silent} says nothing of its latency");
            // Stated by both, it is named too.
            $this->state($one, 'cas_latency', 'CL22');
            $this->assertSame([['memory_type', 'module_capacity', 'cas_latency']], $this->named(), $silent);
            Product::query()->whereKey([$one->id, $other->id])->update(['is_active' => false]);
        }
    }

    public function test_what_the_form_does_not_require_makes_no_pair_when_both_state_it_and_it_differs(): void
    {
        $this->form('ram', ['memory_type', 'module_capacity', 'cas_latency'], required: ['memory_type', 'module_capacity']);
        $facts = ['memory_type' => 'DDR4', 'module_capacity' => '32 GB'];
        $this->product('ram', 1000, $facts + ['cas_latency' => 'CL22']);
        $used = $this->product('ram', 800, $facts + ['cas_latency' => 'CL19'], condition: 'used');
        $this->assertSame([], $this->named());

        // It is that one alone that parted them: unsaid, it parts nobody.
        AttributeValue::query()->where('product_id', $used->id)->whereRelation('definition', 'key', 'cas_latency')->firstOrFail()->delete();
        $this->assertCount(1, $this->named());
    }

    public function test_what_the_form_requires_is_stated_by_both_or_there_is_no_pair(): void
    {
        $this->form('ram', ['memory_type', 'module_capacity', 'module_type', 'mpn'], required: ['memory_type', 'module_capacity', 'mpn']);
        $facts = ['memory_type' => 'DDR4', 'module_type' => 'SO-DIMM'];
        $new = $this->product('ram', 1000, $facts);
        $used = $this->product('ram', 800, $facts, condition: 'used');
        $this->assertSame([], $this->named(), 'neither says its capacity');
        $this->state($used, 'module_capacity', '32 GB');
        $this->assertSame([], $this->named(), 'the new one does not say its capacity');
        // The code only names the item: required or not, it is asked of nobody.
        $this->state($new, 'module_capacity', '32 GB');
        $this->assertSame([['memory_type', 'module_capacity', 'module_type']], $this->named());
    }

    public function test_a_pair_is_on_the_page_only_while_the_older_offer_costs_less(): void
    {
        $this->form('ssd', ['form_factor']);
        foreach ([['new', 'used'], ['new', 'open_box'], ['open_box', 'used']] as [$newer, $older]) {
            $first = $this->product('ssd', 1000, ['form_factor' => 'M.2 2280'], condition: $newer);
            $second = $this->product('ssd', 1000, ['form_factor' => 'M.2 2280'], condition: $older);
            foreach ([[1000, 0], [1200, 0], [999, 1]] as [$price, $pairs]) {
                $second->variants()->update(['price' => $price]);
                $this->assertCount($pairs, $this->home()['pairs'], "{$newer} for 1000, {$older} for {$price}");
            }
            Product::query()->whereKey([$first->id, $second->id])->update(['is_active' => false]);
        }
    }

    public function test_two_prices_that_are_written_alike_make_no_pair(): void
    {
        $this->form('ssd', ['form_factor']);
        [$new, $used] = [$this->product('ssd', 1000, ['form_factor' => 'M.2 2280']), $this->product('ssd', 999, ['form_factor' => 'M.2 2280'], condition: 'used')];
        // A buyer reads whole crowns, a half as the next one: «1 000 Kč» and «1 000 Kč» in the first two and in the last.
        foreach ([[1000, 999.6, 0], [1000, 999.5, 0], [1000, 999.4, 1], [1000.6, 1000.5, 0], [1000.5, 1000.4, 1], [1000.4, 999.5, 0]] as [$one, $other, $pairs]) {
            $new->variants()->update(['price' => $one]);
            $used->variants()->update(['price' => $other]);
            $this->assertCount($pairs, $this->home()['pairs'], "new for {$one}, used for {$other}");
        }
    }

    public function test_a_stand_in_pair_is_not_shown_beside_a_newer_offer_for_no_more(): void
    {
        $this->form('ssd', ['form_factor']);
        $facts = ['form_factor' => 'M.2 2280'];
        $this->product('ssd', 1000, $facts, condition: 'open_box');
        $this->product('ssd', 800, $facts, condition: 'used');
        $better = $this->product('ssd', 1200, $facts);
        $state = function (float $price) use ($better): array {
            $better->variants()->update(['price' => $price]);

            return array_map(fn (array $pair): array => array_column($pair['offers'], 'condition'), $this->home()['pairs']);
        };
        // Dearer than the used one, it makes the pair itself: nothing stands in.
        $this->assertSame([['new', 'used']], $state(801));
        // For the same price as it is written, or for less, the used one saves nothing.
        $this->assertSame([[], [], []], [$state(800), $state(800.4), $state(500)]);

        // Of another size, or sold out and only shown, it cancels nothing.
        $value = AttributeValue::query()->where('product_id', $better->id)->firstOrFail();
        $value->update(['value' => 'M.2 2230']);
        $this->assertSame([['open_box', 'used']], $state(500));
        $value->update(['value' => 'M.2 2280']);
        $this->assertSame([], $state(500));
        $better->variants()->update(['quantity' => 0, 'stock_status' => 'out_of_stock']);
        $better->update(['show_sold_out' => true]);
        $this->assertSame([['open_box', 'used']], $state(500));
    }

    public function test_no_pair_is_shown_beside_a_newer_offer_for_no_more_than_its_older_side(): void
    {
        $this->form('ssd', ['form_factor']);
        $facts = ['form_factor' => 'M.2 2280'];
        foreach ([['new', 'used'], ['open_box', 'used'], ['new', 'open_box']] as [$newer, $older]) {
            $dear = $this->product('ssd', 1000, $facts, condition: $newer);
            $used = $this->product('ssd', 800, $facts, condition: $older);
            $this->assertSame([[$dear->id, $used->id]], $this->paired());
            $cheap = $this->product('ssd', 800, $facts, condition: $newer);
            foreach ([[800, []], [800.4, []], [801, [[$cheap->id, $used->id]]]] as [$price, $pairs]) {
                $cheap->variants()->update(['price' => $price]);
                $this->assertSame($pairs, $this->paired(), "{$newer} for {$price} beside {$older} for 800");
            }
            Product::query()->whereKey([$dear->id, $used->id, $cheap->id])->update(['is_active' => false]);
        }
    }

    public function test_the_newer_side_of_a_pair_is_the_cheapest_offer_of_those_goods_in_its_condition(): void
    {
        $this->form('ssd', ['form_factor', 'interface', 'storage'], required: ['form_factor']);
        $facts = ['form_factor' => 'M.2 2280', 'interface' => 'NVMe'];
        // The dearer one is more alike by its card, the cheaper one only says less.
        $this->product('ssd', 1000, [...$facts, 'storage' => '512 GB']);
        $used = $this->product('ssd', 700, [...$facts, 'storage' => '512 GB'], condition: 'used');
        $cheap = $this->product('ssd', 800, $facts);
        $this->assertSame([[$cheap->id, $used->id]], $this->paired());

        // Without a photo it cannot stand in the pair, and is sold all the same: the dearer one tells no saving in its place.
        $cheap->media()->delete();
        $this->assertSame([], $this->paired());
        $cheap->variants()->update(['quantity' => 0, 'stock_status' => 'out_of_stock']);
        $this->assertCount(1, $this->paired());
    }

    public function test_a_new_offer_beside_an_opened_one_is_the_cheapest_new_one_that_costs_more(): void
    {
        $this->form('ssd', ['form_factor']);
        $facts = ['form_factor' => 'M.2 2280'];
        $this->product('ssd', 1000, $facts);
        $this->product('ssd', 900, $facts, condition: 'open_box');
        $this->assertCount(1, $this->home()['pairs']);
        // Another seller's new one for the price of the opened box.
        $this->product('ssd', 900, $facts);
        $this->assertSame([], $this->home()['pairs']);
    }

    public function test_equal_pairs_stand_in_the_order_of_their_offers_however_the_rows_come(): void
    {
        $this->form('ssd', ['form_factor']);
        foreach (range(1, 5) as $size) {
            $this->product('ssd', 1000, ['form_factor' => "Size {$size}"]);
            $this->product('ssd', 800, ['form_factor' => "Size {$size}"], condition: 'used');
        }
        $ids = Product::query()->orderBy('id')->limit(6)->pluck('id')->chunk(2)->map(fn ($pair): array => $pair->values()->all())->all();
        foreach (['OFF', 'ON'] as $backwards) {
            DB::statement("PRAGMA reverse_unordered_selects = {$backwards}");
            $this->assertSame(array_values($ids), $this->paired(), "rows backwards: {$backwards}");
        }
        DB::statement('PRAGMA reverse_unordered_selects = OFF');
    }

    public function test_a_pair_has_at_least_two_characteristics_and_half_of_the_form_alike(): void
    {
        // Of a form of so many characteristics so many have to be stated alike; of one alone there is no more than that one.
        foreach ([1 => 1, 2 => 2, 3 => 2, 4 => 2, 6 => 3, 7 => 4, 8 => 4] as $asked => $enough) {
            $keys = array_map(fn (int $number): string => "fact_{$number}", range(1, $asked));
            $this->form('ram', $keys);
            foreach ([$enough - 1 => 0, $enough => 1] as $stated => $pairs) {
                $facts = array_fill_keys(array_slice($keys, 0, $stated), 'Alike');
                $offers = [$this->product('ram', 1000, $facts), $this->product('ram', 800, $facts, condition: 'used')];
                $this->assertCount($pairs, $this->home()['pairs'], "{$stated} of {$asked}");
                Product::query()->whereKey(array_column($offers, 'id'))->update(['is_active' => false]);
            }
        }
    }

    public function test_two_parts_of_one_maker_under_two_part_numbers_are_no_pair(): void
    {
        $this->form('ram', ['memory_type', 'module_capacity', 'cas_latency'], required: ['memory_type', 'module_capacity']);
        [$maker, $another] = [Brand::named('Example'), Brand::named('Sample')];
        $facts = ['memory_type' => 'DDR4', 'module_capacity' => '32 GB'];
        $new = $this->product('ram', 1000, $facts);
        // Silent of what tells the two apart, its card alone makes them alike.
        $used = $this->product('ram', 800, $facts, condition: 'used');
        $state = function (?Brand $brand, ?string $one, ?string $other) use ($maker, $new, $used): int {
            $new->update(['brand_id' => $maker->id]);
            $used->update(['brand_id' => $brand?->id]);
            $new->variants()->update(['mpn' => $one]);
            $used->variants()->update(['mpn' => $other]);

            return count($this->home()['pairs']);
        };

        $this->assertSame(0, $state($maker, 'ABC-100', 'ABC-200'));
        $this->assertSame(1, $state($maker, 'ABC-100', 'abc 100'), 'one number in two spellings');
        $this->assertSame([1, 1], [$state($maker, 'ABC-100', null), $state($maker, null, 'ABC-200')], 'one of them states none');
        $this->assertSame([1, 1], [$state($another, 'ABC-100', 'XYZ-200'), $state(null, 'ABC-100', 'XYZ-200')], 'not of one maker');

        // A number written among the characteristics is stated too.
        $this->state($used, 'mpn', 'ABC-200');
        $this->assertSame(0, $state($maker, 'ABC-100', null));
        $this->assertSame(1, $state($maker, 'ABC-200', null));
    }

    public function test_the_most_alike_pair_is_chosen_before_the_cheapest(): void
    {
        $facts = $this->sixFacts();
        $new = $this->product('ram', 1000, $facts);
        // Both name more than a pair shows: it is all that is alike that counts.
        $this->product('ram', 500, Arr::except($facts, 'fact_6'), condition: 'used');
        $alike = $this->product('ram', 900, $facts, condition: 'used');

        $this->assertSame([[$new->id, $alike->id]], $this->paired());
    }

    public function test_of_pairs_as_much_alike_the_cheapest_is_chosen(): void
    {
        $facts = $this->sixFacts();
        $new = $this->product('ram', 1000, $facts);
        $this->product('ram', 900, $facts, condition: 'used');
        $cheapest = $this->product('ram', 500, $facts, condition: 'used');
        $this->product('ram', 700, $facts, condition: 'used');

        $this->assertSame([[$new->id, $cheapest->id]], $this->paired());
    }

    public function test_a_pair_names_the_first_four_of_what_is_the_same(): void
    {
        $facts = $this->sixFacts();
        $this->product('ram', 1000, $facts);
        $this->product('ram', 900, $facts, condition: 'used');

        $this->assertSame([['fact_1', 'fact_2', 'fact_3', 'fact_4']], $this->named());
    }

    public function test_the_first_pair_says_which_kind_of_goods_it_is_of(): void
    {
        $this->form('ssd', ['form_factor']);
        $this->form('cooling', ['chip']);
        foreach (['new' => 0, 'used' => 100] as $condition => $less) {
            $this->product('ssd', 1000 - $less, ['form_factor' => 'M.2 2280'], condition: $condition);
            $this->product('cooling', 9000 - $less, ['chip' => 'X'], condition: $condition);
        }

        // A kind the page has no word for has no figure either.
        $this->assertSame(['ssd', null], array_column($this->home()['pairs'], 'kind'));
    }

    public function test_an_opened_box_makes_a_pair_only_while_nothing_else_does(): void
    {
        $this->form('ssd', ['form_factor']);
        $this->product('ssd', 1000, ['form_factor' => 'M.2 2280']);
        $this->product('ssd', 800, ['form_factor' => 'M.2 2280'], condition: 'open_box');
        $conditions = fn (): array => array_map(fn (array $pair): array => array_column($pair['offers'], 'condition'), $this->home()['pairs']);
        $this->assertSame([['new', 'open_box']], $conditions());

        $this->product('ssd', 700, ['form_factor' => 'M.2 2280'], condition: 'used');
        $this->assertSame([['new', 'used']], $conditions());
    }

    public function test_three_pairs_are_shown_and_different_kinds_come_first(): void
    {
        $this->form('ssd', ['form_factor']);
        $this->form('cpu', ['socket']);
        foreach (['A', 'B', 'C'] as $size) {
            $this->product('ssd', 100, ['form_factor' => $size]);
            $this->product('ssd', 90, ['form_factor' => $size], condition: 'used');
        }
        $this->product('cpu', 9000, ['socket' => 'AM5']);
        $this->product('cpu', 8000, ['socket' => 'AM5'], condition: 'used');

        $pairs = $this->home()['pairs'];

        $this->assertSame(['form_factor', 'socket', 'form_factor'], array_map(fn (array $pair): string => $pair['same'][0]['key'], $pairs));
        // No product stands in two pairs.
        $ids = array_merge(...array_map(fn (array $pair): array => array_column($pair['offers'], 'id'), $pairs));
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    public function test_a_pair_compares_the_ordinary_prices_for_a_customer_of_a_group_too(): void
    {
        $this->form('ssd', ['form_factor']);
        $new = $this->product('ssd', 1000, ['form_factor' => 'M.2 2280']);
        $this->product('ssd', 800, ['form_factor' => 'M.2 2280'], condition: 'used');
        $group = CustomerGroup::query()->create(['name' => 'Partners', 'is_active' => true]);
        CustomerGroupPrice::query()->create(['customer_group_id' => $group->id, 'product_variant_id' => $new->variants()->value('id'), 'price' => 600]);
        $this->actingAs(Customer::query()->create(['name' => 'Partner', 'email' => 'partner@example.test', 'password' => 'secret-password',
            'customer_group_id' => $group->id, 'is_active' => true]), 'customer');

        $this->assertEquals([1000, 800], array_column($this->home()['pairs'][0]['offers'], 'price'));
    }

    public function test_a_condition_says_what_the_shop_wrote_of_it_and_nothing_before_that(): void
    {
        $this->product('ssd', 1000, [], condition: 'used');
        $this->assertNull($this->home()['conditions'][0]['meaning']);

        BuyerNotes::save(['conditions' => ['used' => ['cs' => 'Vyzkoušeno u nás.', 'uk' => 'Працює.']]]);
        $this->assertSame('Vyzkoušeno u nás.', $this->home()['conditions'][0]['meaning']['cs']);
    }

    public function test_the_price_ranges_hold_every_offer_exactly_once(): void
    {
        // Two prices are what a border would be rounded to: a border no offer costs is taken instead.
        foreach ([1000, 2000, 3000, 4000, 5000, 6000, 7000, 8000, 9000] as $price) {
            $this->product('ssd', $price, []);
        }

        $ranges = $this->home()['budgets']['ranges'];

        $this->assertCount(3, $ranges);
        $this->assertSame(9, array_sum(array_column($ranges, 'count')));
        $this->assertSame([null, $ranges[0]['max'], $ranges[1]['max']], array_column($ranges, 'min'));
        foreach ($ranges as $range) {
            $this->assertSame($range['count'], $this->listed($range['href']));
        }
        foreach (array_filter(array_column($ranges, 'max')) as $border) {
            $this->assertFalse(ProductVariant::query()->where('price', $border)->exists());
            $this->assertSame(0, $border % 100);
        }
    }

    public function test_there_are_no_ranges_for_a_few_products_or_for_two_currencies(): void
    {
        foreach ([1000, 2000, 3000, 4000, 5000] as $price) {
            $last = $this->product('ssd', $price, []);
        }
        $this->assertNull($this->home()['budgets']);

        $this->product('ssd', 6000, []);
        $this->assertCount(3, $this->home()['budgets']['ranges']);

        $last->variants()->update(['currency' => 'EUR']);
        $this->assertNull($this->home()['budgets']);
    }

    private function memory(): void
    {
        $this->form('ram', ['module_type', 'memory_type', 'module_capacity']);
    }

    private function state(Product $product, string $key, string $value): void
    {
        AttributeValue::query()->create(['attribute_definition_id' => $this->definition($key)->id, 'product_id' => $product->id, 'value' => $value]);
    }

    /** @return array<string, string> what an offer states of a form of six characteristics, one of them required */
    private function sixFacts(): array
    {
        $keys = array_map(fn (int $number): string => "fact_{$number}", range(1, 6));
        $this->form('ram', $keys, required: ['fact_1']);

        return array_fill_keys($keys, 'Alike');
    }

    /** @return list<list<int>> the products of each pair */
    private function paired(): array
    {
        return array_map(fn (array $pair): array => array_column($pair['offers'], 'id'), $this->home()['pairs']);
    }

    /** @return list<list<string>> what each pair names as the same, by key */
    private function named(): array
    {
        return array_map(fn (array $pair): array => array_column($pair['same'], 'key'), $this->home()['pairs']);
    }

    /** @return array<string, mixed> */
    private function home(): array
    {
        return $this->get('/')->assertOk()->viewData('page')['props'];
    }

    private function listed(string $href): int
    {
        return $this->get($href)->assertOk()->viewData('page')['props']['products']['total'];
    }

    /**
     * @param  list<string>  $keys  what the kind's form asks for in its main section
     * @param  list<string>  $extra  and in the other one
     * @param  list<string>  $required  which of them it marks as required
     */
    private function form(string $category, array $keys, array $extra = [], array $required = []): void
    {
        app(CategoryStandard::class)->syncForm(Category::query()->findOrFail($this->category($category)),
            array_map(fn (string $key): array => ['attribute_definition_id' => $this->definition($key)->id, 'is_required' => in_array($key, $required, true),
                'section' => in_array($key, $extra, true) ? CategoryStandard::EXTRA : CategoryStandard::MAIN], [...$keys, ...$extra]));
    }

    private function definition(string $key): AttributeDefinition
    {
        return AttributeDefinition::query()->firstOrCreate(['key' => $key], ['label' => $key, 'data_type' => 'text', 'is_filterable' => true, 'is_variant' => false]);
    }

    private function category(string $slug): int
    {
        return Category::query()->firstOrCreate(['slug' => $slug], ['name' => strtoupper($slug), 'sort_order' => 50, 'is_active' => true])->id;
    }

    /** @param  array<string, string>  $values */
    private function product(string $category, ?int $price, array $values, string $condition = 'new', string $stock = 'in_stock', bool $visible = true, bool $photo = true): Product
    {
        $number = ++$this->sequence;
        $product = Product::query()->create(['title' => "Part {$number}", 'category_id' => $this->category($category), 'product_type' => 'component',
            'status' => 'published', 'is_active' => $visible, 'published_at' => now()]);
        $product->variants()->create(['condition' => $condition, 'currency' => 'CZK', 'quantity' => $stock === 'in_stock' ? 1 : 0, 'stock_status' => $stock,
            'is_default' => true, 'is_active' => true, 'price' => $price]);
        foreach ($values as $key => $value) {
            AttributeValue::query()->create(['attribute_definition_id' => $this->definition($key)->id, 'product_id' => $product->id, 'value' => $value]);
        }
        if ($photo) {
            $product->media()->create(['type' => 'image', 'disk' => 'public', 'path' => "products/part-{$number}/1.webp", 'verification_status' => 'verified']);
        }

        return $product;
    }
}
