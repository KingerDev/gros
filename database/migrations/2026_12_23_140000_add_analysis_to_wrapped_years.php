<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wrapped_years', function (Blueprint $table) {
            $table->json('analysis')->nullable()->after('comment');
            $table->string('analysis_status', 16)->nullable()->after('analysis');
            $table->string('analysis_error')->nullable()->after('analysis_status');
            $table->timestamp('analysis_started_at')->nullable()->after('analysis_error');
        });

        // ročné ciele (predsavzatia) — oddelené od sporiacich cieľov
        Schema::create('wrapped_resolutions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->string('type', 32);
            $table->decimal('target', 12, 2);
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reason', 500)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wrapped_resolutions');
        Schema::table('wrapped_years', function (Blueprint $table) {
            $table->dropColumn(['analysis', 'analysis_status', 'analysis_error', 'analysis_started_at']);
        });
    }
};
