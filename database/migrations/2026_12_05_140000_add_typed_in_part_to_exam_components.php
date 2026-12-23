<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A part brought in from earlier tests may have those tests' marks typed in
 * it (docs/design/tests-typed-in-part-plan.md): the tests are then not listed
 * on their own for its class, as the old ERP's IX-X periodic tests.
 *
 * Resumable. The live server gets the same in
 * database/updates/tests-typed-in-part-2026-12-05.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('exam_components', 'typed_in_part')) {
            Schema::table('exam_components', function (Blueprint $table) {
                $table->boolean('typed_in_part')->default(false)->after('best_of');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('exam_components', 'typed_in_part')) {
            Schema::table('exam_components', fn (Blueprint $table) => $table->dropColumn('typed_in_part'));
        }
    }
};
