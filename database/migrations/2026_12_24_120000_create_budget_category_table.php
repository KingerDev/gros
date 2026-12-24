<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rozpočet môže pokrývať viac kategórií naraz. budgets.category_id ostáva
 * ako hlavná kategória (farba, ikona); zoznam všetkých je v budget_category.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budgets', function (Blueprint $table) {
            $table->string('name', 60)->nullable()->after('category_id');
        });

        Schema::create('budget_category', function (Blueprint $table) {
            $table->foreignId('budget_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->primary(['budget_id', 'category_id']);
        });

        DB::table('budgets')->whereNotNull('category_id')->orderBy('id')->each(function ($b) {
            DB::table('budget_category')->insert(['budget_id' => $b->id, 'category_id' => $b->category_id]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_category');
        Schema::table('budgets', function (Blueprint $table) {
            $table->dropColumn('name');
        });
    }
};
