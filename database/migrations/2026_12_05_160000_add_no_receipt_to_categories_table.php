<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kategórie, ku ktorým doklad nikdy nebýva (lízing, nájom, predplatné…).
 * Ich transakcie sa nerátajú do pokrytia dokladmi a nepýtajú si bloček.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->boolean('no_receipt')->default(false)->after('is_savings');
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('no_receipt');
        });
    }
};
