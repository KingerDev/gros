<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Koľko sa na cieľ odložilo v ktorom mesiaci ({"2026-12": 88}). Peniaze odložené
 * z tohto mesiaca sa už nedajú minúť, aj keď je cieľ medzitým nasporený.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goals', function (Blueprint $table) {
            $table->json('deposits')->nullable()->after('saved_amount');
        });
    }

    public function down(): void
    {
        Schema::table('goals', function (Blueprint $table) {
            $table->dropColumn('deposits');
        });
    }
};
