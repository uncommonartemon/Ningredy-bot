<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Decision of 2026-12-12: what the storefront says about a configuration follows its units - the last one gone turns
 * «в наличии» into «нет». Before that nothing moved the word when items left, so a configuration sold out earlier may
 * still say «в наличии» with no item in stock. Only that is corrected. A word that disagrees the other way - «нет» or
 * «уточнить» beside items in stock - may have been stated by somebody, and stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('product_variants')->where('stock_status', 'in_stock')
            ->whereNotExists(fn ($units) => $units->select(DB::raw(1))->from('stock_units')
                ->whereColumn('stock_units.product_variant_id', 'product_variants.id')->where('stock_units.status', 'in_stock'))
            ->update(['stock_status' => 'out_of_stock', 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Which configurations said «в наличии» before this and which came to say «нет» since cannot be told apart: the data stays.
    }
};
