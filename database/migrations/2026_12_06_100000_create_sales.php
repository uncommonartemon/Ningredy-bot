<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Decision of 2026-12-06: a sale is a record of its own - one deal, with its day, its buyer,
 * how it was paid and by which paper - and the units sold in it are its lines. Until now a
 * sale was only a state of a unit, so nobody could say who bought what, or that three items
 * left in one deal.
 *
 * A unit keeps its own price and day of sale, as it keeps its purchase: the books go on
 * reading the units. Every unit already sold becomes a sale of its own, without a buyer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->nullable()->unique();
            $table->dateTime('sold_at')->index();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('buyer_name')->nullable();
            $table->string('buyer_contact')->nullable();
            $table->string('payment_method', 20)->nullable();
            $table->string('document', 120)->nullable();
            $table->text('note')->nullable();
            $table->string('currency', 3)->nullable();
            $table->timestamps();
        });

        Schema::table('stock_units', function (Blueprint $table): void {
            $table->foreignId('sale_id')->nullable()->index()->constrained()->nullOnDelete();
        });

        $now = now();
        foreach (DB::table('stock_units')->where('status', 'sold')->orderBy('id')->get(['id', 'sold_at', 'currency', 'updated_at']) as $unit) {
            $soldAt = $unit->sold_at ?? $unit->updated_at ?? $now;
            $saleId = DB::table('sales')->insertGetId(['sold_at' => $soldAt, 'currency' => $unit->currency,
                'created_at' => $now, 'updated_at' => $now]);
            DB::table('sales')->where('id', $saleId)->update(['code' => 'S-'.str_pad((string) $saleId, 6, '0', STR_PAD_LEFT)]);
            DB::table('stock_units')->where('id', $unit->id)->update(['sale_id' => $saleId, 'sold_at' => $soldAt]);
        }
    }

    public function down(): void
    {
        Schema::table('stock_units', function (Blueprint $table): void {
            $table->dropForeign(['sale_id']);
        });
        Schema::table('stock_units', function (Blueprint $table): void {
            $table->dropIndex(['sale_id']);
        });
        Schema::table('stock_units', function (Blueprint $table): void {
            $table->dropColumn('sale_id');
        });
        Schema::dropIfExists('sales');
    }
};
