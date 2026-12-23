<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ročné zhrnutie (Wrapped). Kým rok nie je uzavretý, `data` sa pri každom
     * otvorení prepočíta; po uzavretí ostane zmrazené, aby sa dalo porovnávať
     * aj po rokoch a neskoršie úpravy transakcií ho nemenili.
     */
    public function up(): void
    {
        Schema::create('wrapped_years', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->json('data');
            $table->text('comment')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wrapped_years');
    }
};
