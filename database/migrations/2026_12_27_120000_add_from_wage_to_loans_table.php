<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Splátka, ktorú zamestnávateľ strhne z výplaty: z účtu nikdy neodíde, výplata
 * na účet len príde nižšia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->boolean('from_wage')->default(false)->after('next_payment');
        });
    }

    public function down(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->dropColumn('from_wage');
        });
    }
};
