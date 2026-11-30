<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Decision of 2026-11-30: the units are the shop's history of purchases, and a purchase is
 * found by its paper - the number of the invoice, the receipt or the buy-out contract.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_units', function (Blueprint $table): void {
            $table->string('purchase_document', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stock_units', function (Blueprint $table): void {
            $table->dropColumn('purchase_document');
        });
    }
};
