<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whose words a draft's description is (decision of 2026-12-17): the guard of public descriptions
 * cleans what the search wrote and approves what a person wrote or edited as written. The draft
 * says so itself (ProductDraft). A draft made before this cannot be told apart and stays the
 * search's; a draft from an upload or /edit is a person's by its upload mark anyway.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_drafts', function (Blueprint $table): void {
            $table->boolean('description_by_person')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('product_drafts', function (Blueprint $table): void {
            $table->dropColumn('description_by_person');
        });
    }
};
