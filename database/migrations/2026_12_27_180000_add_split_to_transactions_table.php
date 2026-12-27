<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rozdelená platba: jedna objednávka z viacerých kategórií je v databáze viac
 * výdavkov s rovnakým split_id (id prvej časti, ktorá ho má tiež).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            // bez cudzieho kľúča: prvá časť ukazuje sama na seba a mazanie rieši SplitService
            $table->unsignedBigInteger('split_id')->nullable()->index()->after('refund_for_id');
            // čo v tejto časti bolo („slúchadlá“); obchod ostáva v note
            $table->string('split_note', 191)->nullable()->after('split_id');
        });

        Schema::table('receipt_items', function (Blueprint $table) {
            // do ktorej časti rozdelenej platby položka patrí
            $table->foreignId('transaction_id')->nullable()->after('receipt_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('receipt_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('transaction_id');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['split_id']);
            $table->dropColumn(['split_id', 'split_note']);
        });
    }
};
