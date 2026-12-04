<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // jeden bloček na transakciu
            $table->foreignId('transaction_id')->unique()->constrained()->cascadeOnDelete();
            // UID dokladu z eKasy (O-…) — podľa neho sa pozná dvakrát nahratý bloček
            $table->string('uid', 64)->nullable();
            $table->string('merchant', 191)->nullable();
            $table->dateTime('issued_at')->nullable();
            $table->decimal('total', 12, 2)->nullable();
            $table->string('file_path', 191);
            $table->string('original_name', 191)->nullable();
            // ok | mismatch (súčet položiek nesedí so sumou dokladu) | failed
            $table->string('status', 16)->default('failed');
            $table->string('error', 191)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'uid']);
        });

        Schema::create('receipt_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('receipt_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            // názov presne ako na bločku — kľúč, podľa ktorého sa pamätajú opravy
            $table->string('raw_name', 191);
            $table->string('name', 191);
            $table->string('category', 32)->default('ine');
            // item | deposit (záloha za obal) | discount (zľava, ktorá sa nedala priradiť položke)
            $table->string('kind', 16)->default('item');
            $table->decimal('quantity', 12, 3)->default(1);
            $table->string('unit', 16)->nullable();
            $table->decimal('unit_price', 12, 2)->default(0);
            // zľava už odrátaná z total
            $table->decimal('discount', 12, 2)->default(0);
            $table->decimal('total', 12, 2);
            $table->timestamps();

            $table->index('raw_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_items');
        Schema::dropIfExists('receipts');
    }
};
