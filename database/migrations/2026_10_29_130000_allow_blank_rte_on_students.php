<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| RTE can be "not given" (owner, 2026-10-29): an Excel import with a blank
| RTE cell leaves it empty, and Students -> Incomplete data lists those
| students. Yes and No stay as they are; nothing is rewritten. Safe to run
| again: changing a column to what it already is changes nothing.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->boolean('is_rte')->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        DB::table('students')->whereNull('is_rte')->update(['is_rte' => false]);

        Schema::table('students', function (Blueprint $table) {
            $table->boolean('is_rte')->default(false)->change();
        });
    }
};
