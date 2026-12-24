<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a price is named by, beside the model and the condition, and how the person wants the answer (decision of 2026-12-24). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('buyout_requests', function (Blueprint $table): void {
            $table->unsignedSmallInteger('quantity')->default(1);
            // {age, extras, accounts, specs}: only what the person said; null when nothing.
            $table->json('details')->nullable();
            // call, message, email; null when the person left it to the shop.
            $table->string('reply', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('buyout_requests', function (Blueprint $table): void {
            $table->dropColumn(['quantity', 'details', 'reply']);
        });
    }
};
