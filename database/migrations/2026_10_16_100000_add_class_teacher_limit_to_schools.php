<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many sections one teacher may be class teacher of, at once, in a
 * session - the school's to set (owner, 2026-10-16: "wo school admin or
 * principal decide karega"). 1 keeps the old rule: one teacher, one section.
 *
 * Resumable: the column is added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('schools', 'class_teacher_limit')) {
            return;
        }

        Schema::table('schools', function (Blueprint $table) {
            $table->unsignedTinyInteger('class_teacher_limit')->default(1)->after('rte_quota_percent');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('schools', 'class_teacher_limit')) {
            return;
        }

        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn('class_teacher_limit');
        });
    }
};
