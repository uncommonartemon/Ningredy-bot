<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An index for every column that refers to a row of another table (decision of 2026-12-22). MySQL makes one for a foreign
 * key by itself, SQLite leaves it to the application (https://www.sqlite.org/foreignkeys.html, section 3), and nobody had
 * made them: to find the characteristics of one product the database read the characteristics of the whole shop, and it did
 * so for every product of a list. The time grew as the square of the catalog.
 */
return new class extends Migration
{
    private const array COLUMNS = [
        'attribute_values' => ['product_id', 'product_variant_id'],
        'attribute_definitions' => ['attribute_group_id'],
        'attribute_definition_category' => ['category_id'],
        'categories' => ['parent_id'],
        'product_media' => ['product_id', 'product_variant_id'],
        'product_sources' => ['product_id', 'product_variant_id', 'product_draft_id'],
        'product_drafts' => ['approved_product_id', 'approved_variant_id', 'ai_run_id', 'telegram_update_id', 'reviewed_by_user_id'],
        'stock_units' => ['product_variant_id'],
        'sales' => ['customer_id'],
        'carts' => ['customer_id'],
        'customers' => ['customer_group_id'],
        'customer_group_prices' => ['product_variant_id'],
        'ai_runs' => ['telegram_update_id'],
        'ai_operations' => ['telegram_update_id'],
        'product_gallery_recipe_versions' => ['product_gallery_recipe_id'],
        'product_source_attempts' => ['product_gallery_recipe_version_id'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            // One that leads an index already - MySQL's own, or one made by hand - needs no second.
            $led = array_map(fn (array $index): string => $index['columns'][0], Schema::getIndexes($table));
            foreach (array_diff($columns, $led) as $column) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($column));
            }
        }
    }

    /** Only what `up()` made, by the name it gives; under MySQL a foreign key keeps the index it stands on. */
    public function down(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $names = array_column(Schema::getIndexes($table), 'name');
            foreach ($columns as $column) {
                if (in_array("{$table}_{$column}_index", $names, true)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex([$column]));
                }
            }
        }
    }
};
