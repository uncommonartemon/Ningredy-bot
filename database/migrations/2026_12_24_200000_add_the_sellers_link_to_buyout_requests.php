<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What a seller follows a request by, and what the two sides say to each other there (decision of 2026-12-24). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('buyout_requests', function (Blueprint $table): void {
            // The key of the seller's page, and its hash: a page is looked up by the hash (BuyoutLink::find).
            $table->string('link_key', 64)->nullable();
            $table->string('link_hash', 64)->nullable()->unique();
            // When the price that stands was named, and when the thing came to the shop.
            $table->timestamp('offered_at')->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->text('seller_message')->nullable();
            // agreed, declined, withdrew: what the seller did last on their page, and why, when they said it.
            $table->string('seller_answer', 16)->nullable();
            $table->text('seller_reason')->nullable();
        });

        // Not through the model: `updated_at` is what the yearly deletion counts from, and nobody touched these requests.
        DB::table('buyout_requests')->orderBy('id')->select(['id', 'status', 'updated_at'])->each(function (object $request): void {
            // Written out here, not taken from the application: a migration stays as it ran, whatever the code becomes.
            $key = bin2hex(random_bytes(16));
            DB::table('buyout_requests')->where('id', $request->id)->update(['link_key' => $key, 'link_hash' => hash('sha256', $key),
                // The day of an older price was not written down; it is no later than the last change.
                'offered_at' => $request->status === 'offered' ? $request->updated_at : null]);
        });
    }

    public function down(): void
    {
        Schema::table('buyout_requests', function (Blueprint $table): void {
            $table->dropUnique(['link_hash']);
            $table->dropColumn(['link_key', 'link_hash', 'offered_at', 'arrived_at', 'seller_message', 'seller_answer', 'seller_reason']);
        });
    }
};
