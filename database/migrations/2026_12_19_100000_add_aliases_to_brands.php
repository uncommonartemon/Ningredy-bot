<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A brand's other spellings (decision of 2026-12-19): one maker came under two names («WD» and
 * «Western Digital») and the shop had two brands of it. When two are joined, the name that goes
 * stays with the one that stays, and a card approved later under it gets that brand
 * (`Brand::named()`). Existing brands start with none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brands', function (Blueprint $table) {
            $table->json('aliases')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('brands', function (Blueprint $table) {
            $table->dropColumn('aliases');
        });
    }
};
