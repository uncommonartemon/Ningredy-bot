<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Decision of 2026-12-12: a write-off is an operation of its own, like a sale. An item that left the stock without
 * a sale says when it left and why: lost, broken, used for parts, not found when the shelf was counted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_units', function (Blueprint $table): void {
            $table->dateTime('written_off_at')->nullable();
            $table->string('write_off_reason', 255)->nullable();
        });
        // An item written off before the day was kept: the last time its row was touched is the nearest the books know.
        DB::table('stock_units')->where('status', 'written_off')->update(['written_off_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('stock_units', function (Blueprint $table): void {
            $table->dropColumn(['written_off_at', 'write_off_reason']);
        });
    }
};
