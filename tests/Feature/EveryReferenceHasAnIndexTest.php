<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Decision of 2026-12-22: SQLite makes no index for a foreign key, and without one «the rows of this product» is read by
 * going through the whole table, once for every product of a list. A new table is caught here, not by a slow shop.
 */
class EveryReferenceHasAnIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_column_that_refers_to_another_table_leads_an_index(): void
    {
        $without = [];
        $references = 0;
        foreach (array_column(Schema::getTables(), 'name') as $table) {
            $led = array_map(fn (array $index): string => $index['columns'][0], Schema::getIndexes($table));
            foreach (Schema::getForeignKeys($table) as $key) {
                $references++;
                if (! in_array($key['columns'][0], $led, true)) {
                    $without[] = $table.'.'.$key['columns'][0];
                }
            }
        }

        $this->assertGreaterThan(30, $references);
        $this->assertSame([], $without, 'Add ->index() beside ->constrained() in the migration.');
    }

    public function test_the_migration_adds_what_is_missing_once_and_takes_its_own_away(): void
    {
        $migration = require database_path('migrations/2026_12_22_100000_index_what_refers_to_another_table.php');
        $names = fn (string $table): array => array_column(Schema::getIndexes($table), 'name');

        // Run again on a base that has them - one made by hand, or MySQL's own - it adds nothing.
        $before = $names('attribute_values');
        $migration->up();
        $this->assertSame($before, $names('attribute_values'));
        $this->assertContains('attribute_values_product_id_index', $before);

        $migration->down();
        $this->assertNotContains('attribute_values_product_id_index', $names('attribute_values'));
        $this->assertContains('attribute_product_unique', $names('attribute_values'));
        $migration->up();
        $this->assertEqualsCanonicalizing($before, $names('attribute_values'));
    }
}
