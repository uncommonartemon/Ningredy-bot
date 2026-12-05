<?php

namespace Tests\Unit;

use App\Services\Catalog\ProductCardPayload;
use PHPUnit\Framework\TestCase;

/**
 * Decision of 2026-12-05: a card carries the characteristics it shows, four, not every one the
 * product has. The server picks them in the order the page's `cardAttributes()` gives.
 */
class ProductCardShownTest extends TestCase
{
    private function value(string $key, ?array $group = null, int $order = 0): array
    {
        return ['key' => $key, 'value' => $key, 'sort_order' => $order, 'group' => $group];
    }

    public function test_the_chosen_characteristics_come_first_in_their_order_and_the_rest_fill_up_to_four(): void
    {
        $processor = ['id' => 2, 'name' => 'Processor', 'sort_order' => 10];
        $storage = ['id' => 1, 'name' => 'storage', 'sort_order' => 20];
        $values = [
            $this->value('weight'),
            $this->value('ssd', $storage, 5),
            $this->value('cpu_cores', $processor, 20),
            $this->value('cpu', $processor, 10),
            $this->value('ssd_type', $storage, 5),
            $this->value('colour'),
        ];

        $shown = fn (array $keys): array => array_column(ProductCardPayload::shown($values, $keys), 'key');

        // Nothing chosen: the product page's order - groups by their order, inside by order then key, loose ones last.
        $this->assertSame(['cpu', 'cpu_cores', 'ssd', 'ssd_type'], $shown([]));
        // Chosen ones lead in the chosen order; a chosen key the product lacks is skipped.
        $this->assertSame(['colour', 'ssd', 'cpu', 'cpu_cores'], $shown(['colour', 'ram', 'ssd']));
        $this->assertCount(ProductCardPayload::SHOWN, $shown(['weight', 'colour', 'ssd_type', 'ssd', 'cpu']));
    }

    public function test_groups_of_equal_order_go_by_name_without_regard_to_case_and_a_nameless_group_is_loose(): void
    {
        $values = [
            $this->value('b', ['id' => 7, 'name' => 'beta', 'sort_order' => 0]),
            $this->value('a', ['id' => 9, 'name' => 'Alpha', 'sort_order' => 0]),
            $this->value('n', ['id' => 3, 'name' => ' ', 'sort_order' => 0]),
        ];

        $this->assertSame(['a', 'b', 'n'], array_column(ProductCardPayload::shown($values, []), 'key'));
    }
}
