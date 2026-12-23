<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| A section name can be up to 15 characters (owner, 2026-10-30), up from 10.
| Existing names are untouched. Safe to run again: changing a column to what
| it already is changes nothing.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sections', function (Blueprint $table) {
            $table->string('name', 15)->change();
        });
    }

    public function down(): void
    {
        Schema::table('sections', function (Blueprint $table) {
            $table->string('name', 10)->change();
        });
    }
};
