<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partial CPBM import: a warga may be imported with only a name and/or NIK,
 * and the remaining fields are completed manually afterwards. That requires
 * nik and address to accept NULL instead of forcing placeholder values.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cpbms', function (Blueprint $table) {
            $table->string('nik', 20)->nullable()->change();
            $table->text('address')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('cpbms')->whereNull('nik')->update(['nik' => '']);
        DB::table('cpbms')->whereNull('address')->update(['address' => '']);

        Schema::table('cpbms', function (Blueprint $table) {
            $table->string('nik', 20)->nullable(false)->change();
            $table->text('address')->nullable(false)->change();
        });
    }
};
