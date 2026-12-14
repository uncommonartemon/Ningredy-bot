<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Decision of 2026-12-13: a configuration is an offer - one condition, one price and the items sold so. Two used
 * items of one model at different prices are two configurations with the same SKU, EAN and condition, so the
 * database no longer holds a code unique within a condition. The rule is now «one SKU, or one EAN, in one condition
 * belongs to one product», and the model keeps it (`ProductVariant`): inside that product any number of
 * configurations may carry the code. The plain indexes keep the lookups by code as fast as the unique ones did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table): void {
            $table->dropUnique(['sku', 'condition']);
            $table->dropUnique(['gtin', 'condition']);
            $table->index(['sku', 'condition']);
            $table->index(['gtin', 'condition']);
        });
    }

    public function down(): void
    {
        // Restoring the unique indexes fails while two configurations of a product share a code in one condition, which
        // this rule allows: such offers would have to be merged by hand first. Nothing is deleted to make room.
        Schema::table('product_variants', function (Blueprint $table): void {
            $table->dropIndex(['sku', 'condition']);
            $table->dropIndex(['gtin', 'condition']);
            $table->unique(['sku', 'condition']);
            $table->unique(['gtin', 'condition']);
        });
    }
};
