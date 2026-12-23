<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The order of a class's subjects on Academics -> Class teachers, set by
 * dragging there (owner, 2026-12-02). Read by that page only; null = not
 * arranged, listed after the arranged ones in the usual order.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('class_subject', 'teacher_page_order')) {
            Schema::table('class_subject', fn (Blueprint $table) => $table->unsignedSmallInteger('teacher_page_order')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('class_subject', 'teacher_page_order')) {
            Schema::table('class_subject', fn (Blueprint $table) => $table->dropColumn('teacher_page_order'));
        }
    }
};
