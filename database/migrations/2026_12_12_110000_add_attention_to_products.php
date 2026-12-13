<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A product that waits for a decision (2026-12-12): since when, and what is to be decided. A mark of the admin
 * alone - the storefront never reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dateTime('attention_at')->nullable()->index();
            $table->text('attention_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex(['attention_at']);
            $table->dropColumn(['attention_at', 'attention_note']);
        });
    }
};
