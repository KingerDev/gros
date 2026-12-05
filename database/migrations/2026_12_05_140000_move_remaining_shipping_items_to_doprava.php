<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Prvý presun dopravy do vlastnej kategórie hľadal len názvy začínajúce
     * slovom „Doprava…"; riadky ako „Packeta doručenie do odberného miesta"
     * ostali v „Iné". Tu sa hľadá kdekoľvek v názve. Ručne opravených
     * položiek sa to netýka.
     */
    public function up(): void
    {
        DB::table('receipt_items')
            ->where('category', 'ine')
            ->where('kind', 'item')
            ->where('edited', false)
            ->where(function ($q) {
                foreach (['%doprav%', '%doručen%', '%dorucen%', '%poštovn%', '%postovn%', '%packeta%', '%zásielkov%', '%zasielkov%', '%kuriér%', '%kurier%', '%dobierk%', '%balné%'] as $pattern) {
                    $q->orWhereRaw('LOWER(name) LIKE ?', [$pattern])
                        ->orWhereRaw('LOWER(raw_name) LIKE ?', [$pattern]);
                }
            })
            ->update(['category' => 'doprava']);
    }

    public function down(): void
    {
        // presun sa nedá odlíšiť od položiek, ktoré do dopravy zaradil model
    }
};
