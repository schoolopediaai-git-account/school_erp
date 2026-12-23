<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The built-in board is called "ICSE", not "ICSE / CISCE" - the name schools
 * use for it. Only the untouched built-in label is renamed; a school that
 * renamed it on Settings -> Lists keeps its own name.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('lookups')
            ->where('type', 'board')
            ->where('code', 'ICSE')
            ->where('name', 'ICSE / CISCE')
            ->update(['name' => 'ICSE']);
    }

    public function down(): void
    {
        DB::table('lookups')
            ->where('type', 'board')
            ->where('code', 'ICSE')
            ->where('name', 'ICSE')
            ->update(['name' => 'ICSE / CISCE']);
    }
};
