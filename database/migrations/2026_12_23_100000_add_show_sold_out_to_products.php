<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The exception to «no units, not on the site» (decision of 2026-12-23). A product with no units in stock leaves the
 * storefront by itself and comes back by itself; this switch, set by hand on the product, keeps it there as «out of
 * stock». It is the rare case, so every product starts without it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->boolean('show_sold_out')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('show_sold_out');
        });
    }
};
