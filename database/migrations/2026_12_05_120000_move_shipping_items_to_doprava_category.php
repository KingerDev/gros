<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Doprava a poplatky dostali vlastnú kategóriu položiek. Už prečítané riadky
     * ostali v „Iné" (a keďže sa názov a kategória pamätajú, ostali by tam aj
     * na ďalších dokladoch) — presunú sa podľa názvu.
     */
    public function up(): void
    {
        DB::table('receipt_items')
            ->where('category', 'ine')
            ->where('kind', 'item')
            ->where(function ($q) {
                foreach (['doprava%', 'doručenie%', 'dorucenie%', 'poštovné%', 'postovne%', 'balné%', 'balne%', 'dobierka%'] as $pattern) {
                    $q->orWhereRaw('LOWER(name) LIKE ?', [$pattern]);
                }
            })
            ->update(['category' => 'doprava']);
    }

    public function down(): void
    {
        DB::table('receipt_items')->where('category', 'doprava')->update(['category' => 'ine']);
    }
};
