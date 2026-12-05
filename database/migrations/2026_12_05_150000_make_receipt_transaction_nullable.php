<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Doklad sa dá nahrať už v okne novej transakcie — vtedy transakcia ešte
     * neexistuje a doklad na ňu čaká (transaction_id = null), kým sa neuloží.
     */
    public function up(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->unsignedBigInteger('transaction_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->unsignedBigInteger('transaction_id')->nullable(false)->change();
        });
    }
};
