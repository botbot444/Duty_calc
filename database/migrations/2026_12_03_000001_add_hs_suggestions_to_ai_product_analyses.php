<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The HS headings the photo step suggested (after HsSuggestionValidator), so an analysis
 * shows why those products were listed. Used to narrow the catalogue only, never for rates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_product_analyses', function (Blueprint $table) {
            $table->json('hs_suggestions')->nullable()->after('candidates_sent');
        });
    }

    public function down(): void
    {
        Schema::table('ai_product_analyses', function (Blueprint $table) {
            $table->dropColumn('hs_suggestions');
        });
    }
};
