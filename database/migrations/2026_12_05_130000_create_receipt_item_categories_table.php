<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kategórie položiek, ktoré pri čítaní bločku navrhol model, lebo sa
        // nehodila žiadna zo zabudovaných (config/receipts.php).
        Schema::create('receipt_item_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // „x_" + slug názvu — ukladá sa do receipt_items.category
            $table->string('key', 32);
            $table->string('name', 60);
            $table->timestamps();

            $table->unique(['user_id', 'key']);
        });

        Schema::table('receipt_items', function (Blueprint $table) {
            // názov alebo kategóriu opravil používateľ — má prednosť pred tým, čo vráti model
            $table->boolean('edited')->default(false)->after('kind');
        });
    }

    public function down(): void
    {
        Schema::table('receipt_items', function (Blueprint $table) {
            $table->dropColumn('edited');
        });
        Schema::dropIfExists('receipt_item_categories');
    }
};
