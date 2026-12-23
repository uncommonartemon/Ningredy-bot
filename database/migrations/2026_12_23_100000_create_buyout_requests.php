<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What people offer to the shop from the buyout page (decision of 2026-12-23). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('buyout_requests', function (Blueprint $table): void {
            $table->id();
            // V-000012, from the row's id: what the visitor is told and the shop looks for.
            $table->string('number', 16)->nullable()->unique();
            $table->string('status', 16)->default('new');
            $table->string('lang', 2)->default('cs');
            $table->string('kind', 16);
            $table->string('model', 160);
            $table->string('condition', 16);
            $table->text('description')->nullable();
            $table->unsignedInteger('price')->nullable();
            $table->string('handover', 16);
            $table->string('name', 120);
            $table->string('phone', 40)->nullable();
            $table->string('email', 160)->nullable();
            $table->string('city', 120)->nullable();
            // The names of the pictures on the private disk `buyout`.
            $table->json('photos')->nullable();
            // The shop's own.
            $table->decimal('offer_price', 12, 2)->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('buyout_requests');
    }
};
