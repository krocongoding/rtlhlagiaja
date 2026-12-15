<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pairs an admin reviewed and marked "bukan duplikat", so the duplicate
 * detector stops reporting them. cpbm_a_id is always the smaller id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cpbm_duplicate_ignores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cpbm_a_id')->constrained('cpbms')->cascadeOnDelete();
            $table->foreignId('cpbm_b_id')->constrained('cpbms')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['cpbm_a_id', 'cpbm_b_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cpbm_duplicate_ignores');
    }
};
