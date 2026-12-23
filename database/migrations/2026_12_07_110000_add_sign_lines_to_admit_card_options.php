<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admit card signature lines, each switched on or off for every exam
 * (owner, 2026-12-07): the student's, the class teacher's and a new
 * Accounts line. The principal's line always prints. All three start on.
 *
 * Resumable: each column is added only if missing.
 */
return new class extends Migration
{
    private const COLUMNS = ['sign_student', 'sign_class_teacher', 'sign_accounts'];

    public function up(): void
    {
        $after = 'principal_signature';

        foreach (self::COLUMNS as $column) {
            if (! Schema::hasColumn('admit_card_options', $column)) {
                Schema::table('admit_card_options', fn (Blueprint $table) => $table->boolean($column)->default(true)->after($after));
            }

            $after = $column;
        }
    }

    public function down(): void
    {
        Schema::table('admit_card_options', fn (Blueprint $table) => $table->dropColumn(self::COLUMNS));
    }
};
