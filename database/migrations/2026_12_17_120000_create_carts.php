<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Decision of 2026-12-17: a cart with an address of its own. A cart is a code, the customer who made it when one was
 * signed in, the shop's own note and when it was last opened; a line is a configuration and how many pieces of it. A
 * configuration deleted from the shop takes its lines with it, a deleted customer leaves the cart without a name.
 * Nothing about the goods is copied into a line: it is read as the configuration stands now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carts', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 10)->unique();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->text('note')->nullable();
            $table->dateTime('seen_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('cart_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cart_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->index()->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->timestamps();
            $table->unique(['cart_id', 'product_variant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
    }
};
