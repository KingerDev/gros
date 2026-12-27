<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vlastné čísla k výhľadu: očakávaný príjem v konkrétnych mesiacoch
 * ({"income": {"2027-01": 900}}) a mesiac po škole ({"after": {…}}).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('outlook')->nullable()->after('reserve_profile');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('outlook');
        });
    }
};
