<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Majetok, ktorý úver financuje (auto na lízing, byt na hypotéku). Bez neho
 * čisté imanie ráta celý dlh, ale nie vec, ktorá zaň bola kúpená — po kúpe
 * auta by imanie spadlo o celú jeho cenu, hoci sa len hotovosť zmenila na auto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->decimal('asset_value', 12, 2)->nullable()->after('started_at');
            // ku ktorému dňu hodnota platí — od neho sa počíta strata hodnoty
            $table->date('asset_valued_at')->nullable()->after('asset_value');
            // ročná strata hodnoty v %
            $table->decimal('asset_depreciation', 5, 2)->nullable()->after('asset_valued_at');
        });
    }

    public function down(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->dropColumn(['asset_value', 'asset_valued_at', 'asset_depreciation']);
        });
    }
};
